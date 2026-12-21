<?php

declare(strict_types=1);

use CosminCondur\WordPressToSymfonyBundle\Storage\ArticleRepository;
use CosminCondur\WordPressToSymfonyBundle\Storage\PostgreSQLStorage;
use CosminCondur\WordPressToSymfonyBundle\WordPress\ArticleMapper;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressClient;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressSync;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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

function syncPosts(Connection $db, array $pages, bool $dry = false): array
{
    $http = new MockHttpClient($pages);
    $client = new WordPressClient($http, 'https://cms.example.org/wp-json/wp/v2/posts');
    return (new WordPressSync($client, new ArticleMapper(), new PostgreSQLStorage($db)))->run($dry);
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
    'Total modificat' => [page($batch, 101), page([$last], 102)],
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
$last['slug'] = 'renamed';
$protected = post(1);
$protected['content']['protected'] = true;
$result = syncPosts($db, [page([$protected, $last])]);
check($result === ['active' => 1, 'hidden' => 100] && !$articles->findBySlug('tutorial-1')
    && !$articles->findBySlug('tutorial-101') && $articles->findBySlug('renamed'), 'Schimbare slug, retragere și protecție cu parolă');
syncPosts($db, [page([$last])]);
check((int) $db->fetchOne('SELECT COUNT(*) FROM wordpress_sync_articles') === 101, 'Reimport fără duplicate');
$db->executeStatement("UPDATE wordpress_sync_articles SET source='local' WHERE slug='renamed'");
try {
    syncPosts($db, [page([$last])]);
    throw new RuntimeException('Conflictul de slug trebuia respins');
} catch (UniqueConstraintViolationException) {
    check($articles->findBySlug('renamed') !== null, 'Conflictul cu un slug local nu suprascrie înregistrarea');
}
syncPosts($db, [page([post(3)])]);
syncPosts($db, [page([])]);
check($articles->search('', 1)['total'] === 1 && $articles->findBySlug('renamed'), 'Colecția goală retrage doar articolele WordPress');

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
syncPosts($db, [page([$first, $second])]);
[$first['slug'], $second['slug']] = [$second['slug'], $first['slug']];
syncPosts($db, [page([$first, $second])]);
check($articles->findBySlug('tutorial-11')->title === 'Al doilea articol'
    && $articles->findBySlug('tutorial-12')->title === 'Primul articol', 'Schimb reciproc de slug-uri');
check($articles->search('%', 1)['total'] === 0 && $articles->search('PRIMUL', 1)['items'][0]['category'] === 'Symfony', 'Căutare literală și categorie din JSONB');

$concurrent = testConnection();
$schema = $db->fetchOne('SELECT current_schema()');
$concurrent->executeStatement('SET search_path TO '.$concurrent->quoteIdentifier($schema));
$stale = (static function () use ($concurrent): Generator {
    syncPosts($concurrent, [page([post(13)])]);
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
syncPosts($db, [page([$large, post(22)])]);
check($articles->findBySlug('tutorial-21')->html === $large['content']['rendered']
    && $articles->findBySlug('tutorial-22') !== null, 'Import de peste 2 MiB în mai multe loturi');

migrate($db, false);
check($db->fetchOne("SELECT to_regclass('wordpress_sync_articles')") === null
    && $db->fetchOne("SELECT to_regclass('wordpress_sync_state')") === null, 'Revenire prin Doctrine Migrations');
