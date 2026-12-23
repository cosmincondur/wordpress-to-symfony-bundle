<?php

declare(strict_types=1);

use CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository;
use CosminCondur\WordPressToSymfonyBundle\Storage\PostgreSQLStorage;
use CosminCondur\WordPressToSymfonyBundle\WordPress\ArticleMapper;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressClient;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressSync;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/posts.php';
require __DIR__.'/database.php';

function check(bool $valid, string $label): void
{
    if (!$valid) {
        throw new RuntimeException($label);
    }
    echo "OK  $label\n";
}

function page(array $posts, ?int $total = null): MockResponse
{
    $total ??= count($posts);
    return new MockResponse(json_encode($posts, JSON_THROW_ON_ERROR), ['response_headers' => [
        "X-WP-Total: $total", 'X-WP-TotalPages: '.ceil($total / 100),
    ]]);
}

function syncPosts(Connection $db, array $pages, bool $dry = false, bool $allowEmpty = false, int $limit = 50): array
{
    $http = new MockHttpClient($pages);
    $client = new WordPressClient($http, 'https://cms.example.org/wp-json/wp/v2/posts');
    return (new WordPressSync($client, new ArticleMapper(), new PostgreSQLStorage($db)))->run($dry, $allowEmpty, $limit);
}

$db = testConnection();
prepareDatabase($db);
$articles = new ArticleRepository($db);
$batch = array_map(fn ($i) => post($i), range(1, 100));
$last = post(101, 'A &amp; B');
$second = page([$last], 101);
syncPosts($db, [page($batch, 101), $second]);
parse_str(parse_url($second->getRequestUrl(), PHP_URL_QUERY), $params);
check($params['page'] === '2' && $params['status'] === 'publish' && $articles->search('', 6)['total'] === 101, 'Paginare REST și listare locală');
$article = $articles->findBySlug('tutorial-101');
check($article->title === 'A & B' && $article->tags === ['Tutorial'] && $article->categories === ['Symfony']
    && $article->author === 'Example Author' && $article->coverUrl === 'https://example.org/cover.jpg', 'Mapare date și relații');
syncPosts($db, [page([$last])], true);
check($articles->search('', 1)['total'] === 101, 'Simulare fără efecte');
foreach ([
    'Eroare după prima pagină' => [page($batch, 101), new MockResponse('', ['http_code' => 503])],
    'Total modificat repetat' => [page($batch, 101), page([$last], 102), page($batch, 101), page([$last], 102)],
    'Răspuns incomplet' => [page([$last], 2)],
    'Lipsă headere' => [new MockResponse('[]')],
    'ID duplicat' => [page([$last, $last])],
    'Câmpuri invalide' => [page([['id' => 9, 'status' => 'publish']])],
] as $label => $pages) {
    $failed = false;
    try {
        syncPosts($db, $pages);
    } catch (RuntimeException $error) {
        $failed = true;
    }
    check($failed && $articles->search('', 1)['total'] === 101, $label.' păstrează importul anterior');
}
$retry = page($batch, 101);
syncPosts($db, [page($batch, 101), page([$last], 102), $retry, page([$last], 101)]);
check(str_contains($retry->getRequestUrl(), 'page=1') && $articles->search('', 1)['total'] === 101, 'Reluare integrală după schimbarea totalului');
$last['slug'] = 'renamed';
$protected = post(1);
$protected['content']['protected'] = true;
$state = $db->fetchAssociative('SELECT * FROM wordpress_sync_state');
foreach ([[], [$protected], [$last]] as $posts) {
    try {
        syncPosts($db, [page($posts)], allowEmpty: $posts === [$last]);
        throw new LogicException('Expected import protection.');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), $posts === [$last] ? '--max-hidden-percent' : '--allow-empty')
            && $state === $db->fetchAssociative('SELECT * FROM wordpress_sync_state')
            && $articles->search('', 1)['total'] === 101, 'Oprire fără schimbări la retrageri masive sau colecție goală');
    }
}
$result = syncPosts($db, [page([$protected, $last])], limit: 100);
check($result === ['active' => 1, 'hidden' => 100] && !$articles->findBySlug('tutorial-1')
    && !$articles->findBySlug('tutorial-101') && $articles->findBySlug('renamed'), 'Schimbare slug, retragere și protecție cu parolă');
syncPosts($db, [page([$last])]);
check((int) $db->fetchOne('SELECT COUNT(*) FROM wordpress_sync_articles') === 101, 'Reimport fără duplicate');
$db->executeStatement("UPDATE wordpress_sync_articles SET source='local' WHERE slug='renamed'");
syncPosts($db, [page([$last])]);
check($articles->findBySlug('renamed') && $articles->findBySlug('renamed', 'local'), 'Surse independente cu același slug și ID');
syncPosts($db, [page([])], allowEmpty: true);
check($articles->search('', 1)['total'] === 0 && $articles->findBySlug('renamed', 'local'), 'Colecția goală autorizată retrage doar articolele sursei');

$rich = post(8);
$rich['author'] = 42;
$rich['_embedded']['author'][0] = [
    'id' => 42, 'name' => 'Ana &amp; Dan', 'slug' => 'ana-dan', 'description' => 'Autori',
    'link' => 'https://cms.example.org/author/ana-dan', 'avatar_urls' => [96 => 'https://cms.example.org/avatar.png'],
];
$rich['categories'] = [21];
$rich['tags'] = [32, 33];
$rich['_embedded']['wp:term'] = [
    [['id' => 21, 'name' => 'Web', 'slug' => 'web', 'taxonomy' => 'category']],
    [['id' => 32, 'name' => 'Unu', 'slug' => 'unu', 'taxonomy' => 'post_tag']],
    [['id' => 41, 'name' => 'Avansat', 'slug' => 'avansat', 'taxonomy' => 'level']],
];
$rich['acf'] = [
    'duration' => 0, 'is_premium' => false, 'notes' => null,
    'steps' => [['gallery' => [['ID' => 90, 'mime_type' => 'image/png', 'url' => 'https://cms.example.org/g.png', 'alt' => 'Imagine']]]],
];
$rich['meta'] = ['version' => 2];
$rich['featured_media'] = 51;
$rich['_links']['wp:attachment'] = [['href' => 'https://unrelated.example.org/media']];
$other = post(9);
$other['_links'] = $rich['_links'];
unset($other['_embedded']);
$other['author'] = 3;
$other['featured_media'] = 99;
$other['tags'] = [14];
$response = page([$rich, $other]);
$files = page([
    ['id' => 51, 'post' => 8, 'alt_text' => 'Copertă', 'media_details' => ['width' => 500, 'height' => 260]],
    ['id' => 52, 'post' => 8, 'mime_type' => 'application/pdf', 'source_url' => 'https://cms.example.org/a.pdf'],
    ['id' => 53, 'post' => 9, 'source_url' => 'javascript:alert(1)'],
]);
syncPosts($db, [$response, $files]);
$item = $articles->findBySlug('tutorial-8');
parse_str(parse_url($files->getRequestUrl(), PHP_URL_QUERY), $mediaParams);
check(str_starts_with($files->getRequestUrl(), 'https://cms.example.org/wp-json/wp/v2/media?')
    && $mediaParams['parent'] === '8,9', 'Cerere media comună, doar pe serverul configurat');
check($item->authorId === 42 && $item->author === 'Ana & Dan' && $item->authorSlug === 'ana-dan'
    && $item->authorBio === 'Autori' && $item->authorAvatar === 'https://cms.example.org/avatar.png'
    && $articles->search('ana & dan', 1)['total'] === 1, 'Profilul public și căutarea după autor');
check($item->taxonomies['level'][0]['slug'] === 'avansat' && $item->taxonomies['post_tag'][1]['id'] === 33
    && $item->categories === ['Web'] && $item->tags === ['Unu'], 'Taxonomii personalizate și ID-uri lipsă în răspunsul încorporat');
check(str_contains($response->getRequestUrl(), 'acf_format=standard')
    && $item->customFields == $rich['acf']
    && $item->customFields['is_premium'] === false && $item->customFields['duration'] === 0
    && array_key_exists('notes', $item->customFields) && $item->customFields['notes'] === null
    && $item->meta === $rich['meta'], 'ACF imbricat, valori false, zero, null și metadate native');
check(count($item->media) === 3 && $item->media[0]['cover'] && $item->media[0]['width'] === 500
    && $item->media[0]['alt'] === 'Copertă' && $item->media[1]['mime'] === 'application/pdf'
    && $item->media[2]['alt'] === 'Imagine', 'Copertă deduplicată, PDF și galerie ACF');
$otherItem = $articles->findBySlug('tutorial-9');
check($otherItem->authorId === 3 && $otherItem->media[0]['id'] === 99 && !isset($otherItem->media[1]['url'])
    && !$otherItem->customFields && $otherItem->taxonomies['post_tag'][0]['id'] === 14, 'Fără ACF sau detalii încorporate, URL nesigur ignorat');
try {
    syncPosts($db, [page([$rich]), new MockResponse('', ['http_code' => 500])]);
    throw new LogicException('Eroarea de import media trebuia propagată');
} catch (RuntimeException) {
    check($articles->findBySlug('tutorial-9') !== null, 'Eroarea media păstrează importul anterior');
}
$rich['acf'] = ['duration' => 25];
$rich['_embedded']['author'][0]['name'] = 'Alt autor';
syncPosts($db, [page([$rich]), page([])]);
$updated = $articles->findBySlug('tutorial-8');
check($updated->author === 'Alt autor' && $updated->customFields === ['duration' => 25]
    && count($updated->media) === 1, 'Resincronizare autor, ACF și media fără schimbarea datei articolului');

check($db->fetchOne("SELECT pg_typeof(document)::text FROM wordpress_sync_articles LIMIT 1") === 'jsonb'
    && $db->fetchOne("SELECT original->'acf'->>'duration' FROM wordpress_sync_articles WHERE visible AND source = 'wordpress'") === '25', 'Articol și câmpuri ACF în JSONB');
$before = $db->fetchAssociative('SELECT * FROM wordpress_sync_state');
syncPosts($db, [page([])], true);
check($before === $db->fetchAssociative('SELECT * FROM wordpress_sync_state') && $articles->lastSync() !== null, 'Simularea păstrează ora sincronizării și revizia');

$first = post(11, 'Primul articol');
$second = post(12, 'Al doilea articol');
syncPosts($db, [page([$first, $second])], limit: 100);
[$first['slug'], $second['slug']] = [$second['slug'], $first['slug']];
syncPosts($db, [page([$first, $second])], limit: 100);
check($articles->findBySlug('tutorial-11')->title === 'Al doilea articol'
    && $articles->findBySlug('tutorial-12')->title === 'Primul articol', 'Schimb reciproc de slug-uri');
check($articles->search('%', 1)['total'] === 0 && $articles->search('PRIMUL', 1)['items'][0]['category'] === 'Symfony', 'Căutare literală și categorie din JSONB');

$concurrent = testConnection();
$schema = $db->fetchOne('SELECT current_schema()');
$concurrent->executeStatement('SET search_path TO '.$concurrent->quoteIdentifier($schema));
$stale = (static function () use ($concurrent): Generator {
    syncPosts($concurrent, [page([post(13)])], limit: 100);
    yield from [];
})();
try {
    (new PostgreSQLStorage($db))->replace($stale, false);
    throw new LogicException('A stale import replaced newer content.');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'Another import') && $articles->findBySlug('tutorial-13') !== null, 'Două conexiuni nu pot publica în ordine inversă');
}

$large = post(21);
$large['content']['rendered'] = str_repeat('text', 300000);
syncPosts($db, [page([$large, post(22)])], limit: 100);
check($articles->findBySlug('tutorial-21')->html === $large['content']['rendered']
    && $articles->findBySlug('tutorial-22') !== null, 'Import de peste 2 MiB în mai multe loturi');

$a = post(21);
$b = post(22);
$a['parent'] = 1;
$b['parent'] = 2;
$b['slug'] = $a['slug'];
$b['date_gmt'] = '2015-03-10T09:00:00';
$b['modified_gmt'] = '2026-11-10T09:00:00';
$a['acf'] = [
    'group' => [['related' => [['ID' => 80, 'post_status' => 'draft', 'post_content' => 'PRIVATE_DRAFT']]]],
    'article' => ['ID' => 91, 'post_password' => 'PRIVATE_PASSWORD'],
    'user' => ['ID' => 32, 'user_email' => 'PRIVATE_EMAIL'],
];
$a['_embedded']['author'][0]['acf'] = ['relation' => $a['acf']['user']];
syncPosts($db, [page([$a, $b])]);
$stored = $db->fetchAssociative("SELECT original, document FROM wordpress_sync_articles WHERE source = 'wordpress' AND external_id = 21");
check(!str_contains(implode('', $stored), 'PRIVATE_')
    && json_decode($stored['original'], true)['acf']['user'] === 32
    && $articles->findBySlug('tutorial-21', parentId: 1)->customFields == [
        'group' => [['related' => [80]]], 'article' => 91, 'user' => 32,
    ], 'Obiectele ACF devin ID-uri în ambele coloane, inclusiv în relații imbricate');
try {
    $articles->findBySlug('tutorial-21');
    throw new LogicException('Expected ambiguous slug.');
} catch (UnexpectedValueException) {
    check($articles->findBySlug('tutorial-21', parentId: 2)->parentId === 2
        && $articles->search('', 1)['items'][0]['external_id'] === 21, 'Părinți diferiți și ordonare după publicare');
}
try {
    syncPosts($db, [page([$a, ['parent' => 1] + $b])]);
    throw new LogicException('Expected conflicting paths to fail.');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), '#21') && str_contains($error->getMessage(), '#22')
        && $articles->findBySlug('tutorial-21', parentId: 2), 'Conflictul sub același părinte identifică ambele articole');
}
syncPosts($db, [page([$a])]);

// Exercise the migration on a populated database from the previous release.
migrate($db, true, CosminCondur\WordPressToSymfonyBundle\Migrations\Version20261221070000::class);
$db->executeStatement("UPDATE wordpress_sync_articles SET document = document - 'parentId'");
migrate($db, true);
check($articles->findBySlug('tutorial-21', parentId: 1)?->parentId === 1
    && $articles->search('example author', 1)['total'] === 1, 'Actualizarea bazei populate păstrează părintele și autorul');
migrate($db, false);
check($db->fetchOne("SELECT to_regclass('wordpress_sync_articles')") === null
    && $db->fetchOne("SELECT to_regclass('wordpress_sync_state')") === null, 'Revenire prin Doctrine Migrations');
