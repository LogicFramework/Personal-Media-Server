<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\Fetcher;

/**
 * The public WordPress REST API: the latest posts, read without credentials.
 * A post whose title names a season and episode is an episode, any other post a movie.
 */
final class WordPressRestAdapter extends FetchingAdapter
{
    public function method(): string
    {
        return 'wordpress';
    }

    public function discover(Fetcher $fetcher, SourceEndpoint $source): ?array
    {
        $result = $this->page($fetcher, $source, $source->url('wp-json/wp/v2/posts?per_page=50&orderby=date&order=desc&_fields=id,date_gmt,link,title'));

        if ($result === null || $result->contentType !== 'application/json') {
            return null;
        }

        $posts = json_decode($result->body, true, 8);

        if (! is_array($posts) || ! array_is_list($posts)) {
            return null;
        }

        $items = [];

        foreach ($posts as $post) {
            $title = is_array($post) ? ($post['title']['rendered'] ?? null) : null;
            $link  = is_array($post) ? ($post['link'] ?? null) : null;

            if (! is_string($title) || ! is_string($link)) {
                continue;
            }

            $parsed  = TitleParser::parse($title);
            $items[] = new ExternalItem(
                $parsed['kind'],
                $parsed['name'],
                $link,
                $parsed['season'],
                $parsed['episode'],
                self::date($post['date_gmt'] ?? null),
                guid: isset($post['id']) && is_int($post['id']) ? 'wp:' . $post['id'] : null,
            );
        }

        return $items;
    }
}
