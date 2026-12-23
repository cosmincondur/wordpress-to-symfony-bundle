# WordPress to Symfony Bundle

Importă una sau mai multe colecții REST WordPress în Symfony 7.4 sau 8.1+. Stocarea implicită folosește PostgreSQL prin conexiunea Doctrine DBAL a aplicației. Poți furniza și un serviciu de stocare propriu. Bundle-ul nu înregistrează rute, controllere, formulare de autentificare sau un serviciu PDO global.

```mermaid
flowchart LR
    CLI["wordpress:sync"] --> Sync[WordPressSync]
    API["WordPress REST API"] --> Client[WordPressClient]
    Client --> Mapper[ArticleMapper]
    Mapper --> Article["Article + JSON filtrat"]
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

Ai nevoie de PHP 8.4.1+, Composer 2 și Symfony 7.4 sau 8.x de la 8.1. Pentru stocarea implicită folosește PostgreSQL, Doctrine DBAL 4 și driverul PHP pdo_pgsql. Integrarea a fost verificată pe PostgreSQL 17.

Într-un proiect nou, rețeta Symfony Flex pentru DoctrineBundle configurează și ORM. Comenzile de mai jos îl instalează explicit. Pentru o aplicație DBAL configurată manual, ORM rămâne opțional.

### Din GitHub

Din directorul aplicației Symfony, configurează repository-ul și instalează versiunea de dezvoltare.

```bash
composer config repositories.wordpress vcs https://github.com/cosmincondur/wordpress-to-symfony-bundle.git
composer require doctrine/doctrine-bundle doctrine/doctrine-migrations-bundle doctrine/orm 'cosmincondur/wordpress-to-symfony-bundle:dev-main'
```

După publicarea tagului `v0.1.0`, poți înlocui `dev-main` cu `^0.1`. Dacă pachetul este indexat pe Packagist, poți omite comanda `composer config`.

### Dintr-o copie locală

Pune directorul `wordpress-to-symfony-bundle` lângă directorul aplicației. Rulează aceste comenzi din aplicație.

```bash
composer require doctrine/doctrine-bundle doctrine/doctrine-migrations-bundle doctrine/orm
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

Într-o aplicație Symfony Flex cu HttpClient activ, colecția implicită `wordpress` folosește direct `%env(WORDPRESS_API_URL)%`. Poți instala pachetul înainte de a seta variabila. Pentru opțiuni suplimentare, creează `config/packages/wordpress_to_symfony.yaml`.

```yaml
wordpress_to_symfony:
    endpoint: '%env(WORDPRESS_API_URL)%'
    # username: '%env(WORDPRESS_USERNAME)%'
    # password: '%env(WORDPRESS_APP_PASSWORD)%'
    # collections:
    #     pages:
    #         endpoint: 'https://cms.example.org/wp-json/wp/v2/pages'
    # http_client: 'http_client'
    # connection: 'doctrine.dbal.default_connection'
    # lock_path: '%kernel.project_dir%/var/wordpress.lock'
```

În `.env.local` setează adresa finală a colecției, fără parametri sau redirecționări. De exemplu, `WORDPRESS_API_URL=https://cms.example.org/wp-json/wp/v2/posts`. Pentru un tip personalizat expus prin REST, înlocuiește `posts` cu valoarea din `rest_base`. Dacă accesul necesită autentificare, configurează ambele câmpuri de autentificare și folosește HTTPS și o parolă de aplicație WordPress. Păstrează secretele în mediul aplicației. Folosește acces anonim sau un cont cu drepturi minime, de exemplu Subscriber, și menține ACF actualizat. Fiecare colecție suplimentară are propriile opțiuni `username` și `password`. Bundle-ul nu copiază credențialele colecției implicite.

## Actualizarea unei instalări existente

1. Aplică migrările de mai jos înainte de a porni noua comandă. A doua migrare adaugă părintele, data publicării și autorul și schimbă unicitatea slugului. Revenirea la schema veche cere sluguri vizibile unice global.
2. Verifică datele vechi, inclusiv articolele retrase. Interogarea orientativă de mai jos afișează doar identificatori. Verifică și eventualele copii din cache, exporturi și backupuri.
3. Rulează `wordpress:sync --dry-run`, apoi sincronizarea completă pentru fiecare sursă. Importul rescrie articolele active cu relațiile ACF filtrate. **Migrarea și sincronizarea nu curăță conținutul rândurilor ascunse.** Verifică separat politica de retenție și comanda de ștergere de mai jos. Schimbă în WordPress parolele articolelor care au fost expuse.
4. Dacă ai implementat `StorageInterface`, adaptează semnătura și verificările descrise la final.

```sql
SELECT source, external_id, slug, visible
FROM wordpress_sync_articles
WHERE original @? '$.**.acf.** ? (exists(@.post_password) || exists(@.post_status) || exists(@.user_email))'
   OR document @? '$.customFields.** ? (exists(@.post_password) || exists(@.post_status) || exists(@.user_email))';
```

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

Migrările creează `wordpress_sync_articles` și `wordpress_sync_state`. Datele normalizate și răspunsul REST cu relațiile ACF filtrate se păstrează în coloanele JSONB `document` și `original`. Câmpurile ACF se găsesc în `document->'customFields'`. JSONB păstrează valorile, dar ordinea cheilor obiectelor poate diferi de răspunsul HTTP. Revenirea migrării șterge ambele tabele ale bundle-ului.

La actualizarea prototipului elimină `sqlite_path`, aplică migrarea și rulează un import complet din WordPress. Migrarea nu citește baza veche. Păstrează separat orice înregistrare locală absentă din WordPress.

## Entități Doctrine ORM și XML

Aplicațiile cu Doctrine ORM 3 și SimpleXML pot citi direct tabelele sincronizate. Cu `doctrine.orm.auto_mapping: true`, DoctrineBundle descoperă fișierele din [config/doctrine](config/doctrine). Cu `auto_mapping: false`, adaugă explicit maparea următoare la managerul conectat la baza importului. Altfel, `doctrine:migrations:diff` poate propune `DROP TABLE` pentru tabelele sincronizate. Verifică SQL-ul înainte de aplicare.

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
# Pentru colecția suplimentară configurată mai sus
php bin/console wordpress:sync --source=pages --dry-run
php bin/console wordpress:sync --source=pages
```

Aliasul `app:wordpress:sync` păstrează compatibilitatea cu implementarea inițială. Comanda poate fi rulată periodic prin cron. Directorul fișierului de blocare trebuie să existe și să permită scrierea. Comanda previne execuții simultane locale. Pentru rulare din PHP poți injecta `WordPressSync` și apela `run(dryRun: true)`.

- Se citește întreaga colecție de articole publicate, câte 100 pe pagină, în ordinea ID-ului. Sunt excluse articolele protejate cu parolă. Sunt verificate antetele de paginare, ordinea și numărul rezultatelor.
- Importul pregătește datele înainte de a deschide tranzacția. Pentru volume mari, PHP folosește spațiul temporar local. Rolul PostgreSQL folosit pentru sincronizare are nevoie de dreptul TEMP, de citire și scriere în tabelele bundle-ului. Datele se încarcă în loturi într-un tabel temporar. O eroare sau o simulare anulează tranzacția. Dacă între timp alt proces a salvat o revizie, importul învechit se oprește.
- Fiecare rulare citește colecția completă. Dacă totalul se schimbă în timpul paginării, importul reîncepe o singură dată de la prima pagină. Pentru HTTP 502, 503 și 504, clientul implicit face cel mult două reîncercări pe cerere. Un serviciu `http_client` personalizat gestionează singur reîncercările.
- La fiecare import, articolele absente devin invizibile numai în sursa aleasă. O colecție fără articole publice oprește importul, inclusiv când toate au parolă. Folosește `--allow-empty` doar pentru a autoriza explicit acest caz.
- Pentru o colecție negoală, retragerea a **peste 50%** dintre articolele vizibile anterior oprește importul. Articolele noi nu compensează retragerile. Verifică mai întâi rezultatul cu `--dry-run`, apoi poți alege un prag pentru acea rulare prin `--max-hidden-percent=75` (0–100). Simularea raportează numerele chiar dacă importul real ar fi blocat.
- Un import blocat păstrează versiunea anterioară, inclusiv eventuale articole devenite private între timp. Monitorizează erorile din cron și verifică imediat retragerile legitime.

### ACF, protecția cu parolă și fișiere

Activează **Show in REST API** doar pentru grupurile publice. Formatul `acf_format=standard` permite păstrarea imaginilor și galeriilor cu retur Array. Clientul înlocuiește obiectele WordPress de tip articol și utilizator recunoscute în ACF cu ID-uri înainte de stocare, inclusiv în grupuri imbricate și în `original`. Dacă lipsește un ID valid, obiectul devine `null`. Filtrul nu poate identifica secrete scrise în câmpuri text, HTML, metadate sau formate personalizate.

Pentru tipuri fără editor, bundle-ul acceptă `content.protected`, `excerpt.protected` sau un boolean REST `wordpress_sync_protected`. Orice semnal adevărat exclude articolul. Dacă lipsește confirmarea explicită că articolul este public, importul se oprește cu ID-ul acestuia. Într-un plugin WordPress poți expune doar indicatorul pentru tipul dorit. Înlocuiește `tutorial` cu numele tipului de conținut.

```php
add_action('rest_api_init', static function () {
    register_rest_field('tutorial', 'wordpress_sync_protected', [
        'get_callback' => static function (array $item): bool {
            $post = get_post($item['id']);
            return !$post || $post->post_password !== '';
        },
        'schema' => ['type' => 'boolean', 'context' => ['view'], 'readonly' => true],
    ]);
});
```

Dacă editorul lipsește, HTML-ul este gol. Pentru un tip exclusiv ACF fără titlu se folosește slugul. Când apare relația `wp:attachment`, clientul cere în loturi `/wp-json/wp/v2/media` pe aceeași instalare, inclusiv pentru colecții cu `rest_namespace` propriu. Pentru adrese fără segmentul `/wp-json/`, clientul folosește subruta vecină `media`. Fișierele binare rămân la sursă.

### Ștergerea articolelor retrase

Pentru stocarea PostgreSQL, `php bin/console wordpress:purge-hidden wordpress` afișează numărul de rânduri ascunse din sursa `wordpress`. Argumentul sursei este obligatoriu. Opțiunea `--execute` șterge definitiv toate rândurile ascunse din sursa respectivă la momentul execuției. Nu șterge date din WordPress, cache sau backupuri.

## Utilizarea datelor

Injectează `CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository` în serviciul aplicației care citește PostgreSQL.

```php
$article = $repository->findBySlug('primii-pasi');
$duration = $article?->customFields['durata_minute'] ?? null;
$results = $repository->search('Symfony', 1);
$lastSync = $repository->lastSync();
$page = $repository->findBySlug('contact', source: 'pages', parentId: 12);
$pages = $repository->search('', 1, source: 'pages');
```

Rezultatele includ doar articole vizibile din sursa aleasă, implicit `wordpress`. Listarea folosește data publicării, apoi ID-ul descrescător. Dacă mai mulți părinți au pagini cu același slug, `findBySlug()` cere `parentId` pentru a evita afișarea paginii greșite. Pentru rădăcină folosește `0`.

HTML-ul importat poate conține scripturi. Într-o aplicație Twig cu `symfony/html-sanitizer` instalat și activat, sanitizează la afișare și păstrează escaparea implicită pentru text.

```twig
<h1>{{ article.title }}</h1>
{{ article.html|sanitize_html }}
```

### Stocare proprie

Pentru stocare proprie implementează [StorageInterface](src/Storage/StorageInterface.php) și setează `wordpress_to_symfony.storage` la ID-ul serviciului. Fiecare element primit are ca cheie ID-ul articolului și conține `article` și `original`. Metoda `replace()` primește acum și al treilea parametru `ImportPolicy $policy = new ImportPolicy()`. Izolează operațiile după `$policy->source`. Consumă integral iteratorul înainte de publicare, inclusiv în simulare. Înainte de confirmarea unui import real, apelează `$policy->check($active, $hidden, $previous)`, unde `$previous` numără articolele vizibile anterior în acea sursă. Respectă tranzacția și întoarce numărul de articole active și retrase. Când folosești stocare proprie, aplicația furnizează și citirea datelor. În acest caz poți omite migrarea și configurarea PostgreSQL.

## Teste

```bash
composer install
export WORDPRESS_TEST_DATABASE_URL='postgresql://localhost/wordpress_bundle_test'
composer test
```

Configurează o bază PostgreSQL de test dedicată, cu dreptul de creare a schemelor. Comanda rulează PHPUnit și testele de integrare. Testele folosesc răspunsuri HTTP simulate și creează scheme izolate, eliminate la final. Verifică migrarea în ambele direcții, sincronizarea, revenirea tranzacțiilor și concurența între două conexiuni. Un kernel Symfony separat verifică DBAL cu și fără ORM, mapările XML, schema migrată, stocarea personalizată, comanda și aliasul.

## Licență

Bundle-ul este distribuit sub [licența MIT](LICENSE).
