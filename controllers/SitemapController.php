<?php

class SitemapController
{
  // Public pages worth letting Google index. Keep in sync with the public
  // (non-auth, non-role-gated) routes in the frontend's src/Routes.jsx.
  // Auth pages, onboarding, "/" (a client-side redirect to /home) and
  // anything behind ProtectedRoute/RoleRoute are intentionally excluded.
  // Google ignores <changefreq> and <priority>, so only <loc>/<lastmod> are emitted.
  private const STATIC_PAGES = [
    '/home',
    '/events',
    '/about',
    '/how-it-works',
    '/contact',
    '/legal',
    '/terms',
    '/privacy',
    '/refund-policy',
  ];

  public static function siteUrl(): string
  {
    return rtrim(Environment::get('SITE_URL', 'https://ticketer.com.ng'), '/');
  }

  public static function generate(): void
  {
    $db = Database::connect();
    $siteUrl = self::siteUrl();

    $stmt = $db->prepare("
      SELECT slug, updated_at
      FROM events
      WHERE status = 'published'
        AND deleted_at IS NULL
      ORDER BY updated_at DESC
    ");
    $stmt->execute();
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

    foreach (self::STATIC_PAGES as $path) {
      self::printUrl($siteUrl . $path);
    }

    foreach ($events as $event) {
      $lastmod = !empty($event['updated_at'])
        ? date('Y-m-d', strtotime($event['updated_at']))
        : null;

      self::printUrl($siteUrl . '/events/' . rawurlencode($event['slug']), $lastmod);
    }

    echo '</urlset>' . "\n";
  }

  private static function printUrl(string $loc, ?string $lastmod = null): void
  {
    $loc = htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    echo "  <url>\n";
    echo "    <loc>{$loc}</loc>\n";
    if ($lastmod !== null) {
      echo "    <lastmod>{$lastmod}</lastmod>\n";
    }
    echo "  </url>\n";
  }
}
