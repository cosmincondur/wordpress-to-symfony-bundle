<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\WordPress;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class WordPressClient
{
    private const PAGE_SIZE = 100;

    public function __construct(
        private HttpClientInterface $http,
        private string $endpoint,
        private string $username = '',
        #[\SensitiveParameter] private string $password = '',
    ) {}

    /** @return \Generator<int, array{post:array, attachments:list<array>}> */
    public function posts(): \Generator
    {
        $url = parse_url($this->endpoint);
        if (!filter_var($this->endpoint, FILTER_VALIDATE_URL) || !isset($url['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))
            || !in_array($url['scheme'], ['http', 'https'], true)) {
            throw new \RuntimeException('Setează WORDPRESS_API_URL în .env.local la URL-ul colecției, fără parametri sau credențiale.');
        }

        $options = [
            'headers' => ['Accept' => 'application/json'],
            'max_redirects' => 0,
            'timeout' => 15,
            'max_duration' => 60,
        ];
        if ($this->username !== '' || $this->password !== '') {
            if ($url['scheme'] !== 'https' || $this->username === '' || $this->password === '') {
                throw new \RuntimeException('Autentificarea WordPress necesită HTTPS, utilizator și Application Password.');
            }
            $options['auth_basic'] = [$this->username, $this->password];
        }

        $query = [
            'status' => 'publish',
            '_embed' => 'author,wp:featuredmedia,wp:term',
            'acf_format' => 'standard',
        ];
        foreach ($this->pages($this->endpoint, $query, $options) as $posts) {
            $public = [];
            $parents = [];
            foreach ($posts as $post) {
                if (($post['status'] ?? null) !== 'publish') {
                    throw new \RuntimeException("Articolul WordPress #{$post['id']} nu este publicat.");
                }
                if ($this->isProtected($post)) {
                    continue;
                }
                $public[$post['id']] = AcfReferences::sanitize($post);
                if (isset($post['_links']['wp:attachment'])) {
                    $parents[] = $post['id'];
                }
            }

            $attachments = [];
            if ($parents) {
                // Never send credentials to an href supplied by editorial content.
                $mediaUrl = str_contains($this->endpoint, '/wp-json/')
                    ? explode('/wp-json/', $this->endpoint, 2)[0].'/wp-json/wp/v2/media'
                    : dirname(rtrim($this->endpoint, '/')).'/media';
                foreach ($this->pages($mediaUrl, ['parent' => implode(',', $parents)], $options) as $files) {
                    foreach ($files as $file) {
                        if (isset($public[$file['post'] ?? 0])) {
                            $attachments[$file['post']][] = $file;
                        }
                    }
                }
            }
            foreach ($public as $id => $post) {
                yield $id => ['post' => $post, 'attachments' => $attachments[$id] ?? []];
            }
        }
    }

    private function isProtected(array $post): bool
    {
        $signals = [
            $post['content']['protected'] ?? null,
            $post['excerpt']['protected'] ?? null,
            $post['wordpress_sync_protected'] ?? null,
        ];
        if (in_array(true, $signals, true) || ($post['password'] ?? '') !== '') {
            return true;
        }
        if (!in_array(false, $signals, true)) {
            throw new \RuntimeException("Articolul WordPress #{$post['id']}: protecție necunoscută. Expune wordpress_sync_protected ca boolean în REST.");
        }

        return false;
    }

    /** @return \Generator<int, list<array>> */
    private function pages(string $url, array $query, array $options): \Generator
    {
        $total = null;
        $lastId = 0;
        for ($page = 1; ; ++$page) {
            $options['query'] = $query + [
                'context' => 'view', 'orderby' => 'id', 'order' => 'asc',
                'page' => $page, 'per_page' => self::PAGE_SIZE,
            ];
            $response = $this->http->request('GET', $url, $options);
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException(sprintf('WordPress a răspuns cu HTTP %d la pagina %d.', $response->getStatusCode(), $page));
            }

            $headers = $response->getHeaders();
            $count = filter_var($headers['x-wp-total'][0] ?? null, FILTER_VALIDATE_INT);
            $pages = filter_var($headers['x-wp-totalpages'][0] ?? null, FILTER_VALIDATE_INT);
            $total ??= $count;
            if ($count === false || $count < 0 || $pages !== (int) ceil($count / self::PAGE_SIZE)) {
                throw new \RuntimeException("Totaluri WordPress invalide la pagina $page.");
            }
            if ($total !== $count) {
                throw new CollectionChanged("Totalul WordPress s-a schimbat la pagina $page. Reîncearcă sincronizarea.");
            }

            $body = $response->getContent();
            $posts = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $expected = min(self::PAGE_SIZE, $count - ($page - 1) * self::PAGE_SIZE);
            if (!str_starts_with(ltrim($body), '[') || !is_array($posts) || count($posts) !== $expected) {
                throw new \RuntimeException("Pagina WordPress $page este incompletă.");
            }
            foreach ($posts as $post) {
                $id = $post['id'] ?? null;
                if (!is_int($id) || $id <= $lastId) {
                    throw new \RuntimeException("Element invalid, duplicat sau în ordine incorectă la pagina $page.");
                }
                $lastId = $id;
            }
            yield $posts;
            if ($page >= $pages) {
                return;
            }
        }
    }
}
