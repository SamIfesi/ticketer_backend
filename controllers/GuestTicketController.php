<?php

class GuestTicketController
{
  private PDO $db;
  private Request $request;

  public function __construct(Request $request)
  {
    $this->request = $request;
    $this->db      = Database::connect();
  }

  // POST /api/guest/bookings/verify   { reference, guest_token }
  public function verify(): void
  {
    $reference = trim((string) $this->request->input('reference', ''));
    $token     = trim((string) $this->request->input('guest_token', ''));

    if ($reference === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
      Response::validationError(['reference' => 'Payment reference and guest token are required.']);
    }

    $stmt = $this->db->prepare("
      SELECT id FROM bookings
      WHERE paystack_reference = ? AND guest_token = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$reference, $token]);
    $row = $stmt->fetch();

    if (!$row) {
      Response::notFound('Booking not found.');
    }

    try {
      $result = BookingFulfillment::run($reference, (int) $row['id']);
    } catch (\Throwable $e) {
      error_log('Guest verify error: ' . $e->getMessage());
      Response::error('We could not confirm your payment right now. If you were charged, your tickets will be emailed to you shortly.', 500);
      return;
    }

    $paid = in_array($result['status'], ['paid', 'already_paid'], true);

    if (!$paid) {
      Response::error('We could not confirm your payment yet. If you were charged, your tickets will be emailed to you shortly.', 402);
      return;
    }

    Response::success([
      'status'         => $result['status'],
      'paid'           => $paid,
      'tickets_issued' => (int) ($result['booking']['quantity'] ?? 0),
      'booking_id'     => $result['booking']['id'] ?? null,
      'booking_number' => $result['booking']['booking_number'] ?? null,
      'guest_token'    => $token,
    ], $paid ? 'Payment confirmed.' : 'Payment not confirmed yet.');
  }

  // GET /api/guest/tickets/:token
  public function show(array $params): void
  {
    $token = (string) ($params['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
      Response::notFound('Tickets not found.');
    }

    $stmt = $this->db->prepare("
      SELECT b.id, b.booking_number, b.quantity, b.total_amount, b.payment_status,
             b.guest_name, b.guest_email,
             b.unit_price,
             e.id AS event_id, e.title AS event_title, e.slug AS event_slug,
             e.location AS event_location, e.start_date AS event_start_date,
             e.banner_image, e.checkin_mode, e.checkin_days,
             c.name AS category_name,
             tt.name AS ticket_type
      FROM bookings b
      JOIN events e        ON e.id  = b.event_id
      JOIN ticket_types tt ON tt.id = b.ticket_type_id
      LEFT JOIN categories c ON c.id = e.category_id
      WHERE b.guest_token = ? AND b.deleted_at IS NULL
    ");
    $stmt->execute([$token]);
    $booking = $stmt->fetch();

    if (!$booking) {
      Response::notFound('Tickets not found.');
    }

    $tickets = [];
    if ($booking['payment_status'] === Constants::PAYMENT_PAID) {
      $t = $this->db->prepare("
        SELECT id, ticket_number, qr_token, is_used, used_at, attendee_name, attendee_email
        FROM tickets
        WHERE booking_id = ? AND deleted_at IS NULL
        ORDER BY id ASC
      ");
      $t->execute([$booking['id']]);
      $tickets = $t->fetchAll();

      $isMultiDay = ($booking['checkin_mode'] ?? '') === Constants::CHECKIN_MODE_MULTI_DAY;
      foreach ($tickets as &$ticket) {
        QRCodeService::generate($ticket['qr_token']);
        $ticket['qr_code_url'] = QRCodeService::getUrl($ticket['qr_token']);
        $ticket['status']      = $ticket['is_used'] ? 'used' : 'valid';

        if ($isMultiDay) {
          $c = $this->db->prepare("SELECT COUNT(*) FROM ticket_checkins WHERE ticket_id = ?");
          $c->execute([$ticket['id']]);
          $ticket['days_used']  = (int) $c->fetchColumn();
          $ticket['total_days'] = (int) $booking['checkin_days'];
        }

        // Same as the logged-in ticket API: the page only needs the image URL
        unset($ticket['qr_token']);
      }
      unset($ticket);
    }

    unset($booking['id']);
    $booking['tickets'] = $tickets;

    Response::success($booking);
  }
}
