# WordPress to Symfony Bundle

Importă o colecție REST WordPress în Symfony 8.2. Stocarea implicită folosește PostgreSQL prin conexiunea Doctrine DBAL a aplicației. Poți furniza și un serviciu de stocare propriu. Bundle-ul nu înregistrează rute, controllere, formulare de autentificare sau un serviciu PDO global.

```mermaid
flowchart LR
    CLI["wordpress:sync"] --> Sync[WordPressSync]
    API["WordPress REST API"] --> Client[WordPressClient]
    Client --> Mapper[ArticleMapper]
    Mapper --> Article["Article + JSON original"]
    Article --> Sync
    Sync --> Store[StorageInterface]
    Store --> PostgreSQL[PostgreSQLStorage]
    Store --> Custom[Stocare proprie]
    PostgreSQL --> DB[(PostgreSQL · JSONB)]
    DB --> Repo[ArticleRepository]
    DB --> ORM["Doctrine ORM · XML"]
    ORM --> App
    Repo --> App[Aplicația Symfony]
```

## Instalare

Ai nevoie de PHP 8.4.1+, Composer 2 și Symfony 8.2. Pentru stocarea implicită folosește PostgreSQL, Doctrine DBAL 4 și driverul PHP pdo_pgsql. Integrarea a fost verificată pe PostgreSQL 17.

### Din GitHub

Din directorul aplicației Symfony, configurează repository-ul și instalează versiunea de dezvoltare.

```bash
composer config repositories.wordpress vcs https://github.com/cosmincondur/wordpress-to-symfony-bundle.git
composer require doctrine/doctrine-bundle doctrine/doctrine-migrations-bundle 'cosmincondur/wordpress-to-symfony-bundle:dev-main'
```

După publicarea tagului `v0.1.0`, poți înlocui `dev-main` cu `^0.1`. Dacă pachetul este indexat pe Packagist, poți omite comanda `composer config`.

### Dintr-o copie locală

Pune directorul `wordpress-to-symfony-bundle` lângă directorul aplicației. Rulează aceste comenzi din aplicație.

```bash
composer require doctrine/doctrine-bundle doctrine/doctrine-migrations-bundle
composer config repositories.wordpress path ../wordpress-to-symfony-bundle
composer require 'cosmincondur/wordpress-to-symfony-bundle:@dev'
```

### Configurare

Verifică înregistrarea bundle-urilor în `config/bundles.php`.

```php
Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle::class => ['all' => true],
CosminCondur\WordPressToSymfonyBundle\WordPressToSymfonyBundle::class => ['all' => true],
```

Activează Symfony HttpClient și configurează colecția în `config/packages/wordpress_to_symfony.yaml`.

```yaml
http_client: ~

wordpress_to_symfony:
    endpoint: '%env(WORDPRESS_API_URL)%'
    # username: '%env(WORDPRESS_USERNAME)%'
    # password: '%env(WORDPRESS_APP_PASSWORD)%'
    # http_client: 'http_client'
    # connection: 'doctrine.dbal.default_connection'
    # lock_path: '%kernel.project_dir%/var/wordpress.lock'
```

În `.env.local` setează adresa finală a colecției, fără parametri sau redirecționări. De exemplu, `WORDPRESS_API_URL=https://cms.example.org/wp-json/wp/v2/posts`. Pentru un tip personalizat expus prin REST, înlocuiește `posts` cu valoarea din `rest_base`. Dacă accesul necesită autentificare, configurează ambele câmpuri de autentificare și folosește HTTPS și o parolă de aplicație WordPress. Păstrează secretele în mediul aplicației.

## PostgreSQL și migrări

Dacă aplicația are deja o conexiune PostgreSQL, păstrează configurația sa. Opțiunea `connection` primește ID-ul serviciului DBAL. Înregistrează directorul de migrări al pachetului în `doctrine_migrations.migrations_paths`, alături de directoarele aplicației. Exemplu pentru o instalare nouă cu o singură conexiune în `DATABASE_URL`

```yaml
doctrine:
    dbal:
        url: '%env(DATABASE_URL)%'
        charset: UTF8
doctrine_migrations:
    migrations_paths:
        'CosminCondur\WordPressToSymfonyBundle\Migrations': '%kernel.project_dir%/vendor/cosmincondur/wordpress-to-symfony-bundle/migrations'
```

Rulează migrările pe aceeași conexiune pe care o folosește bundle-ul. Verifică mai întâi lista, deoarece comanda Symfony poate include și migrări ale aplicației.

```bash
php bin/console doctrine:migrations:status
php bin/console doctrine:migrations:migrate --dry-run
php bin/console doctrine:migrations:migrate
```

Migrarea creează `wordpress_sync_articles` și `wordpress_sync_state`. Datele normalizate și răspunsul REST se păstrează în coloanele JSONB `document` și `original`. Câmpurile ACF se găsesc în `document->'customFields'`. JSONB păstrează valorile, dar ordinea cheilor obiectelor poate diferi de răspunsul HTTP. Revenirea migrării șterge ambele tabele ale bundle-ului.

La actualizarea prototipului elimină `sqlite_path`, aplică migrarea și rulează un import complet din WordPress. Migrarea nu citește baza veche. Păstrează separat orice înregistrare locală absentă din WordPress.

## Entități Doctrine ORM și XML

Aplicațiile cu Doctrine ORM 3 și SimpleXML pot citi direct tabelele sincronizate. Cu `doctrine.orm.auto_mapping: true`, DoctrineBundle descoperă fișierele din [config/doctrine](config/doctrine). Dacă folosești mapări explicite, adaugă bundle-ul la managerul conectat la aceeași bază ca importul.

```yaml
doctrine:
    orm:
        mappings:
            WordPressToSymfonyBundle:
                type: xml
                is_bundle: true
```

[SyncedArticle](src/Entity/SyncedArticle.php) are cheia compusă `source` și `externalId`. [SyncState](src/Entity/SyncState.php) expune ultima sincronizare și numărul reviziei pentru fiecare sursă. Ambele mapări sunt pentru citire. Importul scrie prin DBAL și funcționează și fără ORM. Rulează migrarea inclusă pentru inițializarea stării, apoi verifică maparea cu `php bin/console doctrine:schema:validate`.

```php
use CosminCondur\WordPressToSymfonyBundle\Entity\SyncedArticle;
use CosminCondur\WordPressToSymfonyBundle\Entity\SyncState;
use Doctrine\ORM\EntityManagerInterface;

// $em este un EntityManagerInterface injectat în serviciul aplicației.
$record = $em->getRepository(SyncedArticle::class)->findOneBy([
    'source' => 'wordpress',
    'slug' => 'primii-pasi',
    'visible' => true,
]);
$article = $record?->toArticle();
$author = $article?->author;
$fields = $article?->customFields;
$state = $em->find(SyncState::class, 'wordpress');
$lastSync = $state?->getSyncedAt();
```

Spre deosebire de metoda `ArticleRepository::findBySlug()`, interogările ORM generale includ și articolele retrase. Filtrează după `visible` pentru afișare publică. Dacă rulezi importul în același proces cu ORM, folosește `$em->refresh($record)` pentru o entitate deja încărcată. Dacă ai o stocare proprie și mapare automată, dezactivează mapările incluse prin `doctrine.orm.mappings.WordPressToSymfonyBundle.mapping: false`.

## Sincronizare

```bash
php bin/console wordpress:sync --dry-run
php bin/console wordpress:sync
```

Aliasul `app:wordpress:sync` păstrează compatibilitatea cu implementarea inițială. Comanda poate fi rulată periodic prin cron. Directorul fișierului de blocare trebuie să existe și să permită scrierea. Comanda previne execuții simultane locale. Pentru rulare din PHP poți injecta `WordPressSync` și apela `run(dryRun: true)`.

- Se citește întreaga colecție de articole publicate, câte 100 pe pagină, în ordinea ID-ului. Sunt excluse articolele protejate cu parolă. Sunt verificate antetele de paginare, ordinea și numărul rezultatelor.
- Importul pregătește datele înainte de a deschide tranzacția. Pentru volume mari, PHP folosește spațiul temporar local. Rolul PostgreSQL folosit pentru sincronizare are nevoie de dreptul TEMP, de citire și scriere în tabelele bundle-ului. Datele se încarcă în loturi într-un tabel temporar. O eroare sau o simulare anulează tranzacția. Dacă între timp alt proces a salvat o revizie, importul învechit se oprește.
- Articolele WordPress absente dintr-un import valid devin invizibile. **O colecție validă, dar goală, retrage toate articolele WordPress din baza configurată.** Pentru alt site sau altă colecție folosește o bază sau o schemă PostgreSQL separată.
- Modelul `Article` conține text, HTML, date UTC, profilul public al autorului, categorii, etichete, taxonomii, câmpuri ACF, metadate native și media, în funcție de ce expune API-ul. Originalul salvat provine din contextul REST `view`.
- Pentru Advanced Custom Fields activează **Show in REST API** doar pentru grupurile destinate publicării. Se solicită `acf_format=standard`. Folosește formatul de retur Array pentru detaliile imaginilor și galeriilor.
- Când WordPress indică relația `wp:attachment`, clientul cere în loturi și colecția vecină `media`. Sunt păstrate URL-urile și metadatele. Fișierele binare rămân la sursă.

## Utilizarea datelor

Injectează `CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository` în serviciul aplicației care citește PostgreSQL.

```php
$article = $repository->findBySlug('primii-pasi');
$duration = $article?->customFields['durata_minute'] ?? null;
$results = $repository->search('Symfony', 1);
$lastSync = $repository->lastSync();
```

Rezultatele includ doar articole vizibile. Aplicația este responsabilă pentru autorizare, sanitizarea HTML-ului și escaparea valorilor importate înainte de afișare.

Pentru stocare proprie implementează [StorageInterface](src/Storage/StorageInterface.php) și setează `wordpress_to_symfony.storage` la ID-ul serviciului. Fiecare element primit are ca cheie ID-ul articolului și conține `article` și `original`. Consumă integral iteratorul înainte de publicare, inclusiv în simulare. Respectă tranzacția și întoarce numărul de articole active și retrase. Când folosești stocare proprie, aplicația furnizează și citirea datelor. În acest caz poți omite migrarea și configurarea PostgreSQL.

## Teste

```bash
composer install
export WORDPRESS_TEST_DATABASE_URL='postgresql://localhost/wordpress_bundle_test'
composer test
```

Configurează o bază PostgreSQL de test dedicată, cu dreptul de creare a schemelor. Testele folosesc răspunsuri HTTP simulate și creează scheme izolate, eliminate la final. Verifică migrarea în ambele direcții, sincronizarea, revenirea tranzacțiilor și concurența între două conexiuni. Un kernel Symfony separat verifică DBAL cu și fără ORM, mapările XML, schema migrată, stocarea personalizată, comanda și aliasul.

## Licență

Bundle-ul este distribuit sub [licența MIT](LICENSE).
