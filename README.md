# Upsonic Bridge

WordPress + PowerPress bridge for Upsonic (Robert Sasuke).

## API v0.10.0

Both namespaces `/wp-json/upsonic/v1` and `/wp-json/boostsn/v1` are supported. Every endpoint requires the existing `X-BoostSN-Token` header. Do not expose the token in the browser or in URL parameters.

### Schedule episodes

- `POST /episodes` (or the existing `POST /draft`)
- `PATCH /episodes/{post_id}` or `PUT /episodes/{post_id}`

Add `post_status: "future"` and at least one date field to the ordinary episode payload:

```json
{
  "post_type": "your_podcast_cpt",
  "feed_slug": "podcast",
  "post_title": "Episode title",
  "media_url": "https://example.com/episode.mp3",
  "post_status": "future",
  "post_date": "2030-06-15 09:00:00",
  "post_date_gmt": "2030-06-15 13:00:00"
}
```

The example assumes WordPress is set to America/Santo_Domingo. `post_date` is local to the WordPress site, `post_date_gmt` is UTC. MySQL datetime or ISO 8601 (including offsets) are accepted. If one is omitted it is calculated from the other. If both are supplied they must denote the same instant. `GET /podcasts` returns the site timezone.

Dates must be valid and at least 65 seconds in the future to schedule. A past or inconsistent schedule returns HTTP 422 rather than publishing immediately. Title and valid HTTP(S) audio are required for scheduled posts. When a scheduled post already exists, send a new date on PATCH to reschedule it, or `post_status: "draft"` to cancel publication. Sending `post_status: "publish"` on a scheduled episode without dates publishes it now. As in WordPress, a publication with an explicitly future date becomes scheduled. Existing draft/publication behavior and the PowerPress metadata format remain compatible.

Creation and all episode reads return the stored `post_status`, `post_date` and `post_date_gmt` (MySQL datetime; floating drafts may have zero GMT dates). Publication is handled by WordPress's native scheduler and requires functioning WP-Cron.

### Complete post inventory

`GET /posts?post_type=your_podcast_cpt&status=all&page=1&per_page=100`

- `post_type`: optional; omit to list all post types discovered by `GET /podcasts`.
- `status`: optional; `all` by default, or `publish`, `private`, `draft`, `pending`, `future`, `trash`, or a registered non-internal custom status.
- `page` starts at 1, `per_page` defaults to 20 and is capped at 100.
- `search` optionally filters by text.

Response contains `posts`, `total`, `pages`, `page`, `per_page`, `has_more`, `next_page`, `statuses`, `post_types` and `timezone`. Fetch every page for the full inventory. Each post includes the existing episode data fields and both date fields, plus:

- `feed_slugs`: feeds which have enclosure metadata on this post.
- `available_feeds`: configured feeds for the post type.
- `is_episode` / `can_manage_episode`: whether an existing episode can be managed with the episode API.
- `feed_slug`: the primary existing feed (null for ordinary posts without enclosure metadata).

Unlike `GET /episodes`, `GET /posts` is not restricted by enclosure metadata and lists ordinary posts, including those without audio. Non-podcast post types remain outside the API scope. Non-episode posts are read-only; write operations on episode endpoints retain their existing feed validation. Revisions, auto-drafts and internal WordPress objects are excluded. Permanently deleted entries cannot be retrieved.

`GET /episodes` retains its existing per-feed filter and pagination, with added dates, site timezone and pagination metadata.

## Updates

Install the release ZIP, not GitHub's automatic source archive. The existing automatic updater continues to use GitHub Releases. WordPress manages download and installation; it depends on the site's update policy and scheduled tasks.
