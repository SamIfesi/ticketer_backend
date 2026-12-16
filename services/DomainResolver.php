<?php

/**
 * Works out which of our domains a request belongs to, so cookies and
 * links follow the domain the user is actually on:
 *   *.ticketer.website  ->  .ticketer.website
 *   *.ticketer.com.ng   ->  .ticketer.com.ng
 * Anything not recognised falls back to the values in .env.
 */
class DomainResolver
{
  /** Registrable domains we serve. Add new ones here. */
  public const BASE_DOMAINS = ['ticketer.com.ng', 'ticketer.website'];

  /** The five sites on each domain. '' = the root (apex) domain. */
  public const SITES = [
    'root'    => '',
    'app'     => 'app',
    'support' => 'support',
    'admin'   => 'admin',
    'dev'     => 'dev',
  ];

  /** Every origin allowed to call the API with credentials (CORS whitelist). */
  public static function allowedOrigins(): array
  {
    $origins = [];

    foreach (self::BASE_DOMAINS as $base) {
      foreach (self::SITES as $sub) {
        $origins[] = 'https://' . ($sub === '' ? '' : $sub . '.') . $base;
      }
    }

    return $origins;
  }

  public static function isAllowedOrigin(string $origin): bool
  {
    return in_array(strtolower($origin), self::allowedOrigins(), true);
  }

  /** Which site the Origin header is: 'root'|'app'|'support'|'admin'|'dev', or null. */
  public static function originSite(): ?string
  {
    $origin = strtolower($_SERVER['HTTP_ORIGIN'] ?? '');

    if (!self::isAllowedOrigin($origin)) {
      return null;
    }

    $host = (string) parse_url($origin, PHP_URL_HOST);

    foreach (self::BASE_DOMAINS as $base) {
      if ($host === $base) {
        return 'root';
      }
      if (str_ends_with($host, '.' . $base)) {
        $sub  = substr($host, 0, -(strlen($base) + 1));
        $site = array_search($sub, self::SITES, true);
        return $site === false ? null : $site;
      }
    }

    return null;
  }

  /**
   * Is the browser calling from one of $sites? Used to keep admin / dev /
   * organizer endpoints reachable only from their own subdomains, since the
   * auth cookie itself is shared by every subdomain.
   *
   * - No Origin header (curl, cron, server-to-server) -> allowed; the token and
   *   role checks still apply.
   * - Set ENFORCE_SITE_ORIGINS=false in .env to switch this off.
   */
  public static function originIsOneOf(array $sites): bool
  {
    if (Environment::get('ENFORCE_SITE_ORIGINS', 'true') === 'false') {
      return true;
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if ($origin === '') {
      return true;
    }

    if (
      Environment::get('APP_ENV', 'production') === 'development'
      && preg_match('/^http:\/\/localhost(:\d+)?$/i', $origin) === 1
    ) {
      return true;
    }

    $site = self::originSite();

    return $site !== null && in_array($site, $sites, true);
  }

  public static function baseFromHost(?string $host): ?string
  {
    $host = strtolower(trim((string) $host));
    $host = explode(':', $host)[0];

    foreach (self::BASE_DOMAINS as $base) {
      if ($host === $base || str_ends_with($host, '.' . $base)) {
        return $base;
      }
    }

    return null;
  }

  /** Domain of the host this request was sent to (the API host). */
  public static function requestBase(): ?string
  {
    return self::baseFromHost($_SERVER['HTTP_HOST'] ?? '');
  }

  /** Domain of the site the browser is on (the Origin header). */
  public static function originBase(): ?string
  {
    $host = parse_url($_SERVER['HTTP_ORIGIN'] ?? '', PHP_URL_HOST);
    return is_string($host) ? self::baseFromHost($host) : null;
  }

  /** Cookie Domain attribute. Must match the host serving the response. */
  public static function cookieDomain(): string
  {
    $base = self::requestBase();

    if ($base !== null) {
      return '.' . $base;
    }

    return Environment::get('COOKIE_DOMAIN', '.' . self::BASE_DOMAINS[1]);
  }

  /** Frontend URL for links built during a request. */
  public static function frontendUrl(): string
  {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    if (self::originBase() !== null && preg_match('#^https://[a-z0-9.-]+$#i', $origin)) {
      return rtrim($origin, '/');
    }

    $base = self::requestBase();
    if ($base !== null) {
      return 'https://app.' . $base;
    }

    return rtrim(Environment::get('FRONTEND_URL', 'https://app.ticketer.website'), '/');
  }
}
