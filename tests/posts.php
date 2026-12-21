<?php

function post(int $id, string $title = 'Primii pași', string $category = 'Symfony'): array
{
    return [
        'id' => $id,
        'status' => 'publish',
        'slug' => 'tutorial-'.$id,
        'date_gmt' => '2026-03-10T09:00:00',
        'modified_gmt' => '2026-03-12T12:00:00',
        'title' => ['rendered' => $title],
        'content' => ['protected' => false, 'rendered' => '<p>Text de test.</p>'],
        'excerpt' => ['rendered' => '<p>Rezumat</p>'],
        '_embedded' => [
            'author' => [['name' => 'Example Author']],
            'wp:featuredmedia' => [['source_url' => 'https://example.org/cover.jpg']],
            'wp:term' => [
                [['taxonomy' => 'category', 'name' => $category]],
                [['taxonomy' => 'post_tag', 'name' => 'Tutorial']],
            ],
        ],
    ];
}
