<?php

declare(strict_types=1);

use CosminCondur\WordPressToSymfonyBundle\Storage\ImportPolicy;
use CosminCondur\WordPressToSymfonyBundle\Storage\StorageInterface;
use CosminCondur\WordPressToSymfonyBundle\WordPress\ArticleMapper;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressClient;
use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once __DIR__.'/posts.php';

final class WordPressClientTest extends TestCase
{
    private const URL = 'https://cms.example.org/blog/wp-json/custom/v1/tutorials';

    public static function invalidEndpoints(): iterable
    {
        yield ['http://cms.example.org/posts', 'reader', 'password'];
        yield [self::URL, 'reader', ''];
        yield [self::URL, '', 'password'];
        yield ['https://reader:password@cms.example.org/posts', '', ''];
        yield ['ftp://cms.example.org/posts', '', ''];
        yield [self::URL.'?status=draft', '', ''];
        yield [self::URL.'#fragment', '', ''];
        yield ['not a URL', '', ''];
    }

    #[DataProvider('invalidEndpoints')]
    public function testInvalidRequestFailsBeforeNetwork(string $url, string $user, string $password): void
    {
        $http = new MockHttpClient();
        $this->expectException(RuntimeException::class);
        try {
            iterator_to_array((new WordPressClient($http, $url, $user, $password))->posts());
        } finally {
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    public function testCredentialsAndMediaStayOnOrigin(): void
    {
        $post = post(2);
        $post['_links']['wp:attachment'] = [['href' => 'https://other.example.org/media']];
        $posts = self::response([$post]);
        $media = self::response([]);
        $client = new WordPressClient(new MockHttpClient([$posts, $media]), self::URL, 'reader', 'password');
        self::assertCount(1, iterator_to_array($client->posts()));
        self::assertStringStartsWith('https://cms.example.org/blog/wp-json/wp/v2/media?', $media->getRequestUrl());
        foreach ([$posts, $media] as $request) {
            $options = $request->getRequestOptions();
            self::assertSame(0, $options['max_redirects']);
            self::assertContains('Authorization: Basic '.base64_encode('reader:password'), $options['headers']);
        }
    }

    public function testNoEditorNeedsAnExplicitPublicSignal(): void
    {
        $post = post(10);
        unset($post['content'], $post['excerpt'], $post['title']);
        $post['acf'] = ['price' => 0];
        $private = ['wordpress_sync_protected' => true] + post(11);
        $public = ['wordpress_sync_protected' => false] + $post;
        $client = new WordPressClient(new MockHttpClient([self::response([$public, $private]), self::response([$post])]), self::URL);
        $items = iterator_to_array($client->posts());
        self::assertSame([10], array_keys($items));
        $article = (new ArticleMapper())->map($items[10]['post']);
        self::assertSame('tutorial-10', $article->title);
        self::assertSame('', $article->html);
        self::assertSame(0, $article->customFields['price']);

        $this->expectExceptionMessage('#10');
        iterator_to_array($client->posts());
    }

    public function testMalformedPostIdentifiedWithoutDumpingContent(): void
    {
        $post = post(38);
        unset($post['title']);
        $client = new WordPressClient(new MockHttpClient([self::response([$post])]), self::URL);
        $storage = $this->createStub(StorageInterface::class);
        $storage->method('replace')->willReturnCallback(static fn (iterable $items) => iterator_to_array($items));
        $this->expectExceptionMessage('#38: Câmp WordPress invalid: title.rendered.');
        (new WordPressSync($client, new ArticleMapper(), $storage))->run();
    }

    public function testNestedUserAndMissingIdsFailClosed(): void
    {
        $post = post(2);
        $post['acf'] = [
            'user' => ['ID' => '7', 'data' => ['user_email' => 'private@example.org'], 'roles' => ['editor']],
            'broken' => ['post_password' => 'private'],
            'post_type' => 'lesson',
        ];
        $client = new WordPressClient(new MockHttpClient([self::response([$post])]), self::URL);
        $item = iterator_to_array($client->posts())[2];
        self::assertSame(['user' => 7, 'broken' => null, 'post_type' => 'lesson'], $item['post']['acf']);
    }

    public function testMediaUrlEncoding(): void
    {
        $post = post(1);
        $post['_embedded']['wp:featuredmedia'][0]['source_url'] = 'https://example.org/centrală-termică 1.png?x=%20';
        $article = (new ArticleMapper())->map($post, [
            ['id' => 2, 'source_url' => 'javascript:alert(1)'],
            ['id' => 3, 'source_url' => "https://example.org/\nfile"],
        ]);
        self::assertSame('https://example.org/central%C4%83-termic%C4%83%201.png?x=%20', $article->coverUrl);
        self::assertArrayNotHasKey('url', $article->media[1]);
        self::assertArrayNotHasKey('url', $article->media[2]);
    }

    public function testLimitComparesAgainstPreviousVisibleCount(): void
    {
        $limits = new ImportPolicy(allowEmpty: true);
        $limits->check(1, 1, 2);
        $limits->check(0, 2, 2);
        $this->expectExceptionMessage('--max-hidden-percent');
        $limits->check(1000, 2, 3);
    }

    private static function response(array $items): MockResponse
    {
        return new MockResponse(json_encode($items, JSON_THROW_ON_ERROR), [
            'response_headers' => ['X-WP-Total: '.count($items), 'X-WP-TotalPages: '.(int) (bool) $items],
        ]);
    }
}
