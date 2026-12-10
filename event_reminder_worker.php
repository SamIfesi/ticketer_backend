<?php

// EVENT REMINDER WORKER
// Runs once daily (cron). Finds events starting in ~2 days,
// queues a reminder email + in-app notification for every
// attendee with a paid booking, then marks the event as
// reminded so it's never sent twice.
//
// HOW TO RUN LOCALLY:
//   php event_reminder_worker.php
//
// HOW TO RUN ON RAILWAY / DOCKER (cron):
//   0 9 * * * php /var/www/html/event_reminder_worker.php
//   (9am daily — adjust to your timezone/preference)

declare(strict_types=1);

require_once __DIR__ . '/config/Environment.php';
Environment::load(__DIR__ . '/.env');

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/config/Constants.php';
require_once __DIR__ . '/services/QueueService.php';
require_once __DIR__ . '/services/NotificationService.php';

$db = Database::connect();

echo "[" . date('Y-m-d H:i:s') . "] Event reminder worker started.\n";

// Find published events starting 47-49 hours from now
// (a 2-hour window so a once-daily cron run doesn't miss
// events that fall just outside a tighter window), that
// haven't been reminded yet.
$stmt = $db->prepare("
    SELECT id, title, slug, location, start_date
    FROM events
    WHERE status = 'published'
      AND deleted_at IS NULL
      AND reminder_sent_at IS NULL
      AND DATE(start_date) = DATE(DATE_ADD(NOW(), INTERVAL 2 DAY))
    ORDER BY start_date ASC
");
$stmt->execute();
$events = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($events)) {
  echo "[" . date('Y-m-d H:i:s') . "] No events need reminders today. Exiting.\n";
  exit;
}

echo "[" . date('Y-m-d H:i:s') . "] Found " . count($events) . " event(s) to remind.\n";

$frontendUrl = rtrim(Environment::get('FRONTEND_URL', 'https://ticketer.website'), '/');

foreach ($events as $event) {
  $eventId = (int) $event['id'];

  echo "[" . date('Y-m-d H:i:s') . "] Processing event #{$eventId} — {$event['title']}\n";

  // Every ticket holder with a paid, non-deleted booking for this event.
  // Falls back to the buyer's email for tickets issued before attendee fields existed.
  $stmt = $db->prepare("
        SELECT DISTINCT
               LOWER(COALESCE(t.attendee_email, u.email, b.guest_email)) AS email,
               COALESCE(t.attendee_name, u.name, b.guest_name)           AS name,
               b.user_id, b.guest_email, b.guest_token
        FROM tickets t
        JOIN bookings b       ON b.id = t.booking_id
        LEFT JOIN users u     ON u.id = b.user_id
        WHERE b.event_id        = ?
          AND b.payment_status  = 'paid'
          AND b.deleted_at      IS NULL
          AND t.deleted_at      IS NULL
    ");
  $stmt->execute([$eventId]);
  $attendees = $stmt->fetchAll(PDO::FETCH_ASSOC);

  if (empty($attendees)) {
    echo "[" . date('Y-m-d H:i:s') . "]   No paid attendees — skipping, marking as reminded.\n";
  } else {
    $eventUrl = "{$frontendUrl}/events/{$event['slug']}";

    $seen = [];
    foreach ($attendees as $attendee) {
      $email = strtolower((string) $attendee['email']);
      if ($email === '' || isset($seen[$email])) {
        continue; // one reminder per email address per event
      }
      $seen[$email] = true;

      // The guest ticket link only goes to the guest buyer themselves
      $pageUrl = (!empty($attendee['guest_token']) && $email === strtolower((string) $attendee['guest_email']))
        ? $frontendUrl . '/guest/tickets/' . $attendee['guest_token']
        : $eventUrl;

      // Queue the reminder email
      QueueService::sendEventReminder(
        $email,
        (string) ($attendee['name'] ?? ''),
        $event['title'],
        $event['start_date'],
        $event['location'] ?? '',
        $pageUrl
      );

      // In-app notification only for registered users
      if ((int) $attendee['user_id'] > 0) {
        NotificationService::eventReminder(
          (int) $attendee['user_id'],
          $eventId,
          $event['title'],
          $event['start_date']
        );
      }
    }

    echo "[" . date('Y-m-d H:i:s') . "]   Queued reminders for " . count($attendees) . " attendee(s).\n";
  }

  $adminStmt = $db->prepare("SELECT id FROM users WHERE role IN ('admin', 'dev') AND is_active = 1");
  $adminStmt->execute();
  $admins = $adminStmt->fetchAll(PDO::FETCH_COLUMN);

  foreach ($admins as $adminId) {
    NotificationService::adminEventReminder(
      (int) $adminId,
      $eventId,
      $event['title'],
      $event['start_date'],
      count($attendees)
    );
  }

  // Mark this event as reminded so it's never processed again,
  // even if the worker re-runs later today.
  $db->prepare("UPDATE events SET reminder_sent_at = NOW() WHERE id = ?")
    ->execute([$eventId]);
}

echo "[" . date('Y-m-d H:i:s') . "] Event reminder worker finished.\n";
