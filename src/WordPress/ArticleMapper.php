<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\WordPress;

use CosminCondur\WordPressToSymfonyBundle\Content\Article;

final class ArticleMapper
{
    public function map(array $post, array $attachments = []): Article
    {
        foreach (['slug', 'date_gmt', 'modified_gmt'] as $key) {
            if (!is_string($post[$key] ?? null) || trim($post[$key]) === '') {
                throw new \UnexpectedValueException("Câmp WordPress invalid: $key.");
            }
        }
        // Editor-less post types omit content entirely.
        if (!array_key_exists('content', $post)) {
            $post['content'] = ['rendered' => ''];
            if (!array_key_exists('title', $post) && is_array($post['acf'] ?? null)) {
                $post['title'] = ['rendered' => $post['slug']];
            }
        }
        foreach (['title', 'content'] as $key) {
            if (!is_string($post[$key]['rendered'] ?? null)) {
                throw new \UnexpectedValueException("Câmp WordPress invalid: $key.rendered.");
            }
        }

        $embedded = $post['_embedded'] ?? [];
        $author = $embedded['author'][0] ?? [];
        $authorId = $post['author'] ?? $author['id'] ?? null;
        $terms = $this->terms($post);
        $fields = is_array($post['acf'] ?? null) ? $post['acf'] : [];
        $cover = $embedded['wp:featuredmedia'][0] ?? [];
        $coverId = $post['featured_media'] ?? $cover['id'] ?? null;
        $files = array_merge($attachments, $embedded['wp:attachment'] ?? [], $this->fieldMedia($fields));
        if ($coverId || isset($cover['source_url'])) {
            array_unshift($files, ['id' => $coverId] + $cover);
        }
        $media = $this->media($files, $coverId || isset($cover['source_url']));

        return new Article(
            slug: $post['slug'],
            title: $this->plainText($post['title']['rendered']),
            html: $post['content']['rendered'],
            excerptHtml: $post['excerpt']['rendered'] ?? '',
            publishedAt: $post['date_gmt'].'Z',
            updatedAt: $post['modified_gmt'].'Z',
            author: isset($author['name']) ? $this->plainText($author['name']) : null,
            coverUrl: ($media[0]['cover'] ?? false) ? ($media[0]['url'] ?? null) : null,
            categories: array_values(array_filter(array_column($terms['category'] ?? [], 'name'), 'is_string')),
            tags: array_values(array_filter(array_column($terms['post_tag'] ?? [], 'name'), 'is_string')),
            authorId: $authorId ?: null,
            authorSlug: $author['slug'] ?? null,
            authorBio: isset($author['description']) ? $this->plainText($author['description']) : null,
            authorAvatar: $this->url($author['avatar_urls'][96] ?? $author['avatar_urls'][48] ?? null),
            authorUrl: $this->url($author['link'] ?? null),
            taxonomies: $terms,
            customFields: $fields,
            meta: is_array($post['meta'] ?? null) ? $post['meta'] : [],
            media: $media,
            parentId: $post['parent'] ?? 0,
        );
    }

    private function terms(array $post): array
    {
        $terms = [];
        foreach ($post['_embedded']['wp:term'] ?? [] as $group) {
            foreach ($group as $term) {
                if (!isset($term['taxonomy'], $term['name'])) {
                    continue;
                }
                $id = $term['id'] ?? null;
                $terms[$term['taxonomy']][$id ?? $term['name']] = [
                    'id' => $id,
                    'slug' => $term['slug'] ?? null,
                    'name' => $this->plainText($term['name']),
                ];
            }
        }
        // WordPress can return fewer embedded terms than IDs, or omit embeddings.
        foreach (['category' => 'categories', 'post_tag' => 'tags'] as $taxonomy => $field) {
            foreach ($post[$field] ?? [] as $id) {
                $terms[$taxonomy][$id] ??= ['id' => $id, 'slug' => null, 'name' => null];
            }
        }

        return array_map('array_values', $terms);
    }

    private function fieldMedia(array $fields): array
    {
        if (is_string($fields['url'] ?? null) && is_string($fields['mime_type'] ?? null)
            && is_int($fields['ID'] ?? $fields['id'] ?? null)) {
            return [$fields];
        }

        $files = [];
        foreach ($fields as $field) {
            if (is_array($field)) {
                array_push($files, ...$this->fieldMedia($field));
            }
        }

        return $files;
    }

    private function media(array $files, bool $hasCover): array
    {
        $media = [];
        foreach ($files as $index => $file) {
            $id = $file['id'] ?? $file['ID'] ?? null;
            $url = $this->url($file['source_url'] ?? $file['url'] ?? null);
            if (!$id && !$url) {
                continue;
            }

            $key = $id ?: $url;
            $media[$key] = array_replace(array_filter([
                'id' => $id,
                'url' => $url,
                'title' => $this->plainText($file['title']['rendered'] ?? $file['title'] ?? ''),
                'alt' => $this->plainText($file['alt_text'] ?? $file['alt'] ?? ''),
                'caption' => $this->plainText($file['caption']['rendered'] ?? $file['caption'] ?? ''),
                'mime' => $file['mime_type'] ?? null,
                'width' => $file['media_details']['width'] ?? $file['width'] ?? null,
                'height' => $file['media_details']['height'] ?? $file['height'] ?? null,
                'cover' => $index === 0 && $hasCover,
            ], static fn ($value) => $value !== null && $value !== ''), $media[$key] ?? []);
        }

        return array_values($media);
    }

    private function url(?string $url): ?string
    {
        if ($url === null || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return null;
        }
        // Encode UTF-8 bytes and spaces without double-encoding existing %XX sequences.
        $url = preg_replace_callback('/[\x80-\xff ]+/', static fn (array $match) => rawurlencode($match[0]), $url);

        return $url && filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            ? $url : null;
    }

    private function plainText(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
