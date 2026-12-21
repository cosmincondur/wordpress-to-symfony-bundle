# WordPress to Symfony Bundle

Importă o colecție REST WordPress în Symfony 7.4. Aplicația poate folosi articolele din SQLite sau poate furniza propriul serviciu de stocare. Bundle-ul nu înregistrează rute, controllere, formulare de autentificare sau un serviciu PDO global.

```mermaid
flowchart LR
    CLI["wordpress:sync"] --> Sync[WordPressSync]
    API["WordPress REST API"] --> Client[WordPressClient]
    Client --> Mapper[ArticleMapper]
    Mapper --> Article["Article + JSON original"]
    Article --> Sync
    Sync --> Store[StorageInterface]
    Store --> SQLite[SQLiteStorage]
    Store --> Custom[Stocare proprie]
    SQLite --> Repo[ArticleRepository]
    Repo --> App[Aplicația Symfony]
```

## Instalare locală

Ai nevoie de PHP 8.2+, Composer 2 și Symfony 7.4. Pentru stocarea implicită activează extensia PDO SQLite și folosește SQLite cu funcțiile JSON. Pune directorul `wordpress-to-symfony-bundle` lângă directorul aplicației. Rulează aceste comenzi din aplicație.

```bash
composer config repositories.wordpress path ../wordpress-to-symfony-bundle
composer require 'cosmincondur/wordpress-to-symfony-bundle:@dev'
```

Dacă Symfony Flex nu l-a înregistrat automat, adaugă bundle-ul în lista din `config/bundles.php`.

```php
CosminCondur\WordPressToSymfonyBundle\WordPressToSymfonyBundle::class => ['all' => true],
```

Activează Symfony HttpClient și configurează colecția în `config/packages/wordpress_to_symfony.yaml`.

```yaml
framework:
    http_client: ~

wordpress_to_symfony:
    endpoint: '%env(WORDPRESS_API_URL)%'
    # username: '%env(WORDPRESS_USERNAME)%'
    # password: '%env(WORDPRESS_APP_PASSWORD)%'
    # http_client: 'http_client'
    # sqlite_path: '%kernel.project_dir%/var/wordpress.sqlite'
    # lock_path: '%kernel.project_dir%/var/wordpress.lock'
```

În `.env.local` setează adresa finală a colecției, fără parametri sau redirecționări. De exemplu, `WORDPRESS_API_URL=https://cms.example.org/wp-json/wp/v2/posts`. Pentru un tip personalizat expus prin REST, înlocuiește `posts` cu valoarea din `rest_base`. Dacă accesul necesită autentificare, configurează ambele câmpuri de autentificare și folosește HTTPS și o parolă de aplicație WordPress. Păstrează secretele în mediul aplicației.

## Sincronizare

```bash
php bin/console wordpress:sync --dry-run
php bin/console wordpress:sync
```

Aliasul `app:wordpress:sync` păstrează compatibilitatea cu implementarea inițială. Comanda poate fi rulată periodic prin cron. Directorul fișierului de blocare și cel al bazei de date trebuie să existe și să permită scrierea. Comanda previne execuții simultane folosind o blocare locală. Pentru rulare din PHP poți injecta `WordPressSync` și apela `run(dryRun: true)`. În acest caz aplicația gestionează concurența.

- Se citește întreaga colecție de articole publicate, câte 100 pe pagină, în ordinea ID-ului. Sunt excluse articolele protejate cu parolă. Sunt verificate antetele de paginare, ordinea și numărul rezultatelor.
- SQLite folosește o bază dedicată unei singure colecții. Schema se inițializează la prima deschidere. Importul pregătește datele într-un tabel temporar înainte de a actualiza înregistrările după ID extern. O eroare sau o simulare păstrează datele anterioare.
- Articolele WordPress absente dintr-un import valid devin invizibile. **O colecție validă, dar goală, retrage toate articolele WordPress din baza configurată.** Pentru alt site sau altă colecție folosește un fișier SQLite separat.
- Modelul `Article` conține text, HTML, date UTC, profilul public al autorului, categorii, etichete, taxonomii, câmpuri ACF, metadate native și media, în funcție de ce expune API-ul. Originalul salvat provine din contextul REST `view`.
- Pentru Advanced Custom Fields activează **Show in REST API** doar pentru grupurile destinate publicării. Se solicită `acf_format=standard`. Folosește formatul de retur Array pentru detaliile imaginilor și galeriilor.
- Când WordPress indică relația `wp:attachment`, clientul cere în loturi și colecția vecină `media`. Sunt păstrate URL-urile și metadatele. Fișierele binare rămân la sursă.

## Utilizarea datelor

Injectează `CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository` în serviciul aplicației care citește SQLite.

```php
$article = $repository->findBySlug('primii-pasi');
$duration = $article?->customFields['durata_minute'] ?? null;
$results = $repository->search('Symfony', 1);
$lastSync = $repository->lastSync();
```

Rezultatele includ doar articole vizibile. Aplicația este responsabilă pentru autorizare, sanitizarea HTML-ului și escaparea valorilor importate înainte de afișare.

Pentru stocare proprie implementează [StorageInterface](src/Storage/StorageInterface.php) și setează `wordpress_to_symfony.storage` la ID-ul serviciului. Fiecare element primit are ca cheie ID-ul articolului și conține `article` și `original`. Consumă integral iteratorul înainte de publicare, inclusiv în simulare. Respectă tranzacția și întoarce numărul de articole active și retrase. Când folosești stocare proprie, aplicația furnizează și citirea datelor. Bundle-ul nu mai înregistrează serviciile SQLite.

## Teste

```bash
composer install
composer test
```

Testele folosesc răspunsuri HTTP simulate și SQLite în memorie. Un kernel Symfony separat verifică integrarea cu ambele tipuri de stocare, comanda și aliasul.
