<?php

class BookingController
{
  private PDO $db;
  private Request $request;

  public function __construct(Request $request)
  {
    $this->request = $request;
    $this->db      = Database::connect();
  }

  // POST /api/bookings
  // Protected: attendee or dev
  // Step 1 of payment flow — creates a pending booking
  // and returns Paystack payment details to React
  public function store(): void
  {
    $user         = $this->request->user;               // null = guest checkout
    $isGuest      = $user === null;
    $userId       = $isGuest ? null : (int) $user['id'];
    $buyerName    = $isGuest ? trim((string) $this->request->input('buyer_name', ''))  : (string) $user['name'];
    $buyerEmail   = $isGuest ? strtolower(trim((string) $this->request->input('buyer_email', ''))) : (string) $user['email'];
    $userEmail    = $buyerEmail;
    $ticketTypeId = (int) $this->request->input('ticket_type_id');
    $quantity     = max(1, (int) $this->request->input('quantity', 1));

    $guestToken = null;
    if ($isGuest) {
      $errors = [];
      if (mb_strlen($buyerName) < 3 || mb_strlen($buyerName) > 150) {
        $errors['buyer_name'] = 'Enter your full name.';
      }
      if (mb_strlen($buyerEmail) > 200 || !filter_var($buyerEmail, FILTER_VALIDATE_EMAIL)) {
        $errors['buyer_email'] = 'Enter a valid email address.';
      }
      if ($errors) {
        Response::validationError($errors);
      }

      $rl = RateLimiter::attempt('guest_booking:' . $this->request->ip(), 10, 600);
      if (!$rl['allowed']) {
        Response::error('Too many attempts. Please try again in a few minutes.', 429);
      }

      $guestToken = bin2hex(random_bytes(32));
    }

    [$attendees, $attendeeErrors] = AttendeeHelper::parse($this->request->input('attendees'), $quantity);
    if ($attendeeErrors) {
      Response::validationError($attendeeErrors);
    }
    $attendeesJson = $attendees ? json_encode($attendees) : null;

    if (!$ticketTypeId) {
      Response::validationError(['ticket_type_id' => 'Please select a ticket type.']);
    }

    // 1. Fetch ticket type + event details
    $stmt = $this->db->prepare("
            SELECT
                tt.*,
                e.id         AS event_id,
                e.title      AS event_title,
                e.status     AS event_status,
                e.location   AS event_location,
                e.start_date AS event_start_date
            FROM ticket_types tt
            JOIN events e ON e.id = tt.event_id
            WHERE tt.id = ?
        ");
    $stmt->execute([$ticketTypeId]);
    $ticketType = $stmt->fetch();

    if (!$ticketType) {
      Response::notFound('Ticket type not found.');
    }

    // 2. Make sure the event is still published
    if ($ticketType['event_status'] !== Constants::EVENT_PUBLISHED) {
      Response::error('This event is no longer available.', 400);
    }

    // 3. Make sure the event hasn't started yet
    if (strtotime($ticketType['event_start_date']) < time()) {
      Response::error('Ticket sales for this event have ended.', 400);
    }

    // 4. Check if sales deadline has passed (if one was set)
    if ($ticketType['sales_end_at'] && strtotime($ticketType['sales_end_at']) < time()) {
      Response::error('Ticket sales for this tier have ended.', 400);
    }

    // 5. Cap quantity at 10 per order
    if ($quantity > 10) {
      Response::error('You can only purchase up to 10 tickets per order.', 400);
    }

    $unitPrice   = (float) $ticketType['price'];
    $totalAmount = $unitPrice * $quantity;

    // ── FIX: wrap availability check + insert in a transaction
    //    with a row lock to prevent race conditions
    $this->db->beginTransaction();

    try {
      // 6. Lock the ticket type row so no concurrent request
      //    can pass the availability check before we commit
      $stmt = $this->db->prepare("
                SELECT quantity, quantity_sold, quantity_held, (quantity - quantity_sold - quantity_held) AS available
                FROM ticket_types
                WHERE id = ?
                FOR UPDATE
            ");
      $stmt->execute([$ticketTypeId]);
      $locked    = $stmt->fetch();
      $available = (int) $locked['available'];

      if ($quantity > $available) {
        $this->db->rollBack();
        Response::error(
          $available === 0
            ? 'Sorry, this ticket is sold out. Please contact the organizer for more information.'
            : "Only {$available} ticket(s) remaining.",
          400
        );
        return;
      }

      // ── FREE TICKET ──────────────────────────────────────
      if ($totalAmount == 0) {
        $stmt = $this->db->prepare("
                    INSERT INTO bookings
                        (user_id, guest_name, guest_email, guest_token, attendees, event_id, ticket_type_id, quantity, unit_price, total_amount, payment_status, paid_at)
                    VALUES
                        (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 'paid', NOW())
                ");
        $stmt->execute([
          $userId,
          $isGuest ? $buyerName  : null,
          $isGuest ? $buyerEmail : null,
          $guestToken,
          $attendeesJson,
          $ticketType['event_id'],
          $ticketTypeId,
          $quantity,
        ]);
        $bookingId = (int) $this->db->lastInsertId();

        // Generate + save the professional booking number now that we have a real id
        $bookingNumber = TokenHelper::generateDisplayId($bookingId, 'BK');
        $this->db->prepare("UPDATE bookings SET booking_number = ? WHERE id = ?")
          ->execute([$bookingNumber, $bookingId]);

        // FIX: manually increment quantity_sold for free tickets
        // The trg_booking_paid trigger only fires on UPDATE not INSERT
        // so we need to do this manually here
        $this->db->prepare("
                    UPDATE ticket_types
                    SET quantity_sold = quantity_sold + ?
                    WHERE id = ?
                ")->execute([$quantity, $ticketTypeId]);

        // Issue one ticket row per quantity purchased
        $tickets = [];
        $stmt    = $this->db->prepare("
                    INSERT INTO tickets (booking_id, user_id, event_id, qr_token, attendee_name, attendee_email)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
        for ($i = 0; $i < $quantity; $i++) {
          $qrToken = TokenHelper::generateQRToken();
          $holder  = AttendeeHelper::forTicket($attendeesJson, $i, $buyerName, $buyerEmail);
          $stmt->execute([
            $bookingId,
            $userId,
            $ticketType['event_id'],
            $qrToken,
            $holder['name'],
            $holder['email'],
          ]);
          $ticketId     = (int) $this->db->lastInsertId();
          $ticketNumber = TokenHelper::generateDisplayId($ticketId, 'TK');
          $this->db->prepare("UPDATE tickets SET ticket_number = ? WHERE id = ?")
            ->execute([$ticketNumber, $ticketId]);

          $tickets[] = [
            'id'            => $ticketId,
            'ticket_number' => $ticketNumber,
            'qr_token'      => $qrToken,
          ];
        }

        $this->db->commit();

        // Ticket counts on this event's detail page just changed —
        // clear it so the next viewer sees accurate availability.
        EventCache::forgetDetail($ticketType['event_id']);

        // Audit log — shows up as a green "Free" entry in Transactions
        $orgStmt = $this->db->prepare("SELECT organizer_id FROM events WHERE id = ?");
        $orgStmt->execute([$ticketType['event_id']]);
        TransactionService::freeTicketIssued([
          'id'               => $bookingId,
          'user_id'          => $userId,
          'event_id'         => $ticketType['event_id'],
          'quantity'         => $quantity,
          'ticket_type_name' => $ticketType['name'],
          'event_title'      => $ticketType['event_title'],
        ], (int) $orgStmt->fetchColumn());

        // Send confirmation email outside the transaction
        QueueService::sendTicketConfirmation(
          $userEmail,
          $buyerName,
          $ticketType['event_title'],
          $ticketType['event_start_date'],
          $ticketType['event_location'] ?? '',
          $ticketType['name'],
          $quantity,
          0,
          $isGuest
            ? DomainResolver::frontendUrl() . '/guest/tickets/' . $guestToken
            : DomainResolver::frontendUrl() . '/my-tickets',
          'free-' . $bookingId
        );
        QueueService::generateTicket($bookingId, 10); // Queue ticket PDF generation

        Response::success([
          'booking_id'     => $bookingId,
          'booking_number' => $bookingNumber,
          'free'           => true,
          'tickets'        => $tickets,
          'guest_token'    => $guestToken,
        ], 'Your free ticket has been issued!');
        return;
      }

      // ── PAID TICKET ──────────────────────────────────────
      // 7. Generate a unique Paystack reference
      $reference = TokenHelper::generatePaystackReference();

      // 8. Create a PENDING booking — stays pending until payment verified
      $stmt = $this->db->prepare("
                INSERT INTO bookings
                    (user_id, guest_name, guest_email, guest_token, attendees, event_id, ticket_type_id, quantity, unit_price, total_amount, paystack_reference, payment_status)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
            ");
      $stmt->execute([
        $userId,
        $isGuest ? $buyerName  : null,
        $isGuest ? $buyerEmail : null,
        $guestToken,
        $attendeesJson,
        $ticketType['event_id'],
        $ticketTypeId,
        $quantity,
        $unitPrice,
        $totalAmount,
        $reference,
      ]);
      $bookingId = (int) $this->db->lastInsertId();

      // Generate + save the professional booking number.
      $bookingNumber = TokenHelper::generateDisplayId($bookingId, 'BK');
      $this->db->prepare("UPDATE bookings SET booking_number = ? WHERE id = ?")
        ->execute([$bookingNumber, $bookingId]);

      // Commit before calling Paystack — no point holding
      // a DB lock while waiting on an external HTTP request
      $this->db->commit();

      // 9. Initialize transaction with Paystack
      try {
        $paystack    = new PaystackService();
        // Split mode: look up the organizer's subaccount BEFORE opening the
        // DB transaction, so a failure here never leaves a pending booking.
        $subaccount = $totalAmount > 0
          ? $this->organizerSubaccount((int) $ticketType['event_id'])
          : null;
        $transaction = $paystack->initializeTransaction(
          $userEmail,
          $totalAmount,
          $reference,
          [
            'booking_id'  => $bookingId,
            'event_title' => $ticketType['event_title'],
            'quantity'    => $quantity,
          ],
          $subaccount
        );

        // ── NEW: transaction audit log ──
        $orgStmt = $this->db->prepare("SELECT organizer_id FROM events WHERE id = ?");
        $orgStmt->execute([$ticketType['event_id']]);
        $organizerId = (int) $orgStmt->fetchColumn();

        TransactionService::paymentInitiated([
          'id'                 => $bookingId,
          'user_id'            => $userId,
          'event_id'           => $ticketType['event_id'],
          'paystack_reference' => $reference,
          'quantity'           => $quantity,
          'unit_price'         => $unitPrice,
          'ticket_type_name'   => $ticketType['name'],
          'event_title'        => $ticketType['event_title'],
        ], $organizerId);
        // ── END NEW ──

        Response::success([
          'booking_id'        => $bookingId,
          'booking_number'    => $bookingNumber,
          'reference'         => $reference,
          'amount'            => $totalAmount,
          'authorization_url' => $transaction['authorization_url'],
          'access_code'       => $transaction['access_code'],
          'guest_token'       => $guestToken,
        ], 'Payment initialized. Complete your payment to confirm booking.');
      } catch (Exception $e) {
        // If Paystack initialization fails, clean up the pending booking
        $this->db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$bookingId]);
        error_log('Paystack init error: ' . $e->getMessage());
        Response::error('Payment initialization failed. Please try again.', 500);
      }
    } catch (Exception $e) {
      if ($this->db->inTransaction()) {
        $this->db->rollBack();
      }
      error_log('Booking store error: ' . $e->getMessage());
      Response::error('Could not complete booking. Please try again.', 500);
    }
  }

  // Split mode only: returns the organizer's Paystack subaccount code.
  // Returns null in transfer mode (normal, un-split payment).
  private function organizerSubaccount(int $eventId): ?string
  {
    if (!Constants::splitMode()) {
      return null;
    }

    $stmt = $this->db->prepare("
      SELECT opd.paystack_subaccount_code
      FROM events e
      JOIN organizer_payment_details opd ON opd.user_id = e.organizer_id
      WHERE e.id = ? AND opd.is_verified = 1
    ");
    $stmt->execute([$eventId]);
    $code = $stmt->fetchColumn();

    if (!$code) {
      Response::error('This event cannot accept payments yet. The organizer has not completed payment setup.', 400);
    }
    return $code;
  }

  public function resume(): void
  {
    $userId       = $this->request->user['id'];
    $ticketTypeId = (int) $this->request->input('ticket_type_id');
    $quantity     = max(1, (int) $this->request->input('quantity', 1));

    // Look for a recent pending booking (within 45 minutes)
    $stmt = $this->db->prepare("
        SELECT b.*, tt.name AS ticket_type_name, e.title AS event_title
        FROM bookings b
        JOIN ticket_types tt ON tt.id = b.ticket_type_id
        JOIN events e ON e.id = b.event_id
        WHERE b.user_id        = ?
          AND b.ticket_type_id = ?
          AND b.quantity       = ?
          AND b.payment_status = 'pending'
          AND b.deleted_at     IS NULL
          AND b.created_at     >= DATE_SUB(NOW(), INTERVAL 45 MINUTE)
        ORDER BY b.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$userId, $ticketTypeId, $quantity]);
    $existing = $stmt->fetch();

    if (!$existing) {
      Response::success(['has_pending' => false]);
      return;
    }
    
    try {
      $prior = BookingFulfillment::run($existing['paystack_reference'], (int) $existing['id']);
      if (in_array($prior['status'], ['paid', 'already_paid'], true)) {
        Response::success(['has_pending' => false, 'already_paid' => true]);
        return;
      }
    } catch (\Throwable $e) {
      // Paystack unreachable: fall through and continue as before
    }

    // Re-initialize with the same reference
    try {
      $paystack    = new PaystackService();
      $userEmail   = $this->request->user['email'];
      $newReference = TokenHelper::generatePaystackReference();
      $subaccount = $this->organizerSubaccount((int) $existing['event_id']);

      $transaction = $paystack->initializeTransaction(
        $userEmail,
        (float) $existing['total_amount'],
        $newReference,
        [
          'booking_id'  => $existing['id'],
          'event_title' => $existing['event_title'],
          'quantity'    => $existing['quantity'],
        ],
        $subaccount
      );

      // Update the booking with the new reference
      $this->db->prepare(
        "UPDATE bookings SET paystack_reference = ? WHERE id = ?"
      )->execute([$newReference, $existing['id']]);

      Response::success([
        'has_pending'    => true,
        'booking_id'     => (int) $existing['id'],
        'booking_number' => $existing['booking_number'],
        'reference'      => $newReference,
        'amount'         => (float) $existing['total_amount'],
        'access_code'    => $transaction['access_code'],
      ]);
    } catch (Exception $e) {
      Response::success(['has_pending' => false]);
    }
  }


  // POST /api/bookings/verify
  // Protected: attendee or dev
  //
  // Thin wrapper: ownership check -> BookingFulfillment::run().
  // All the real work (Paystack check, paid flip, tickets, payouts,
  // notifications, emails) lives in BookingFulfillment so the webhook and
  // the reconciliation worker behave identically.
  //
  // IMPORTANT: this method never marks a booking 'failed'. A non-success
  // Paystack status (abandoned/pending) just means "not paid yet" — the
  // booking stays pending so a later webhook/retry can still fulfil it.
  public function verify(): void
  {
    $reference = trim($this->request->input('reference', ''));
    $userId    = (int) $this->request->user['id'];

    if (empty($reference)) {
      Response::validationError(['reference' => 'Payment reference is required.']);
    }

    // 1. Ownership check BEFORE doing anything
    $stmt = $this->db->prepare("
      SELECT id, user_id FROM bookings
      WHERE paystack_reference = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$reference]);
    $row = $stmt->fetch();

    if (!$row) {
      Response::notFound('Booking not found.');
    }

    if ((int) $row['user_id'] !== $userId) {
      Response::forbidden('This booking does not belong to you.');
    }

    // 2. Fulfil (idempotent — safe if the webhook already did it)
    try {
      $result = BookingFulfillment::run($reference, (int) $row['id']);
    } catch (\Throwable $e) {
      error_log('Booking verify error: ' . $e->getMessage());
      Response::error(
        'We could not confirm your payment right now. If you were charged, your tickets will appear in My Tickets automatically. Otherwise contact support.',
        500
      );
      return;
    }

    $booking = $result['booking'];

    // 3. Paid (now, or already by webhook / earlier call)
    if (in_array($result['status'], ['paid', 'already_paid'], true) && $booking) {
      $c = $this->db->prepare("
        SELECT COUNT(*) FROM tickets WHERE booking_id = ? AND deleted_at IS NULL
      ");
      $c->execute([$booking['id']]);

      Response::success([
        'booking_id'     => (int) $booking['id'],
        'booking_number' => $booking['booking_number'],
        'event'          => $booking['event_title'],
        'tickets_issued' => (int) $c->fetchColumn(),
      ], $result['status'] === 'paid'
        ? 'Payment confirmed! Your tickets have been issued.'
        : 'Booking already confirmed.');
      return;
    }

    // 4. Not paid
    $ps = $result['paystack_status'] ?? null;

    if (in_array($ps, ['abandoned', 'pending', 'ongoing', 'queued'], true)) {
      // Payment still in progress or the popup was closed early. Do NOT fail it.
      Response::error(
        'Your payment has not been confirmed yet. If you were charged, your tickets will appear automatically within a few minutes.',
        409
      );
      return;
    }

    if ($ps === 'amount_mismatch') {
      Response::error('Payment amount does not match. Please contact support.', 400);
      return;
    }

    Response::error('Payment was not successful. Please try again.', 400);
  }

  // GET /api/bookings/mine
  public function myBookings(): void
  {
    $userId = $this->request->user['id'];

    $stmt = $this->db->prepare("
            SELECT
                b.id,
                b.booking_number,
                b.quantity,
                b.unit_price,
                b.total_amount,
                b.payment_status,
                b.paid_at,
                b.refunded_at,
                b.created_at,
                e.id         AS event_id,
                e.title      AS event_title,
                e.location   AS event_location,
                e.start_date AS event_start_date,
                e.banner_image,
                tt.name      AS ticket_type
            FROM bookings b
            JOIN events       e  ON e.id  = b.event_id
            JOIN ticket_types tt ON tt.id = b.ticket_type_id
            WHERE b.user_id    = ?
              AND b.deleted_at IS NULL
            ORDER BY b.created_at DESC
        ");
    $stmt->execute([$userId]);

    Response::success(['bookings' => $stmt->fetchAll()]);
  }

  // GET /api/bookings/:id
  public function show(array $params): void
  {
    $bookingId = (int) $params['id'];
    $userId    = $this->request->user['id'];
    $role      = $this->request->user['role'];

    $stmt = $this->db->prepare("
            SELECT
                b.*,
              b.booking_number,
                e.title        AS event_title,
                e.location     AS event_location,
                e.start_date   AS event_start_date,
                e.organizer_id,
                tt.name        AS ticket_type,
                COALESCE(b.guest_name,  u.name)  AS attendee_name,
                COALESCE(b.guest_email, u.email) AS attendee_email
            FROM bookings b
            JOIN events       e  ON e.id  = b.event_id
            JOIN ticket_types tt ON tt.id = b.ticket_type_id
            LEFT JOIN users   u  ON u.id  = b.user_id
            WHERE b.id         = ?
              AND b.deleted_at IS NULL
        ");
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch();

    if (!$booking) {
      Response::notFound('Booking not found.');
    }

    // Only the attendee, the event organizer, or dev can view this
    $isOwner     = (int) $booking['user_id']      === $userId;
    $isOrganizer = (int) $booking['organizer_id'] === $userId;
    $isAdmin     = in_array($role, [Constants::ROLE_ADMIN, Constants::ROLE_DEV], true);

    if (!$isOwner && !$isOrganizer && !$isAdmin) {
      Response::forbidden('You do not have access to this booking.');
    }

    // Fetch tickets for this booking
    $stmt = $this->db->prepare("
            SELECT id, ticket_number, qr_token, is_used, used_at, created_at, attendee_name, attendee_email
            FROM tickets
            WHERE booking_id = ? AND deleted_at IS NULL
        ");
    $stmt->execute([$bookingId]);
    $booking['tickets'] = $stmt->fetchAll();

    Response::success(['booking' => $booking]);
  }

  // GET /api/organizer/events/:id/bookings
  public function eventBookings(array $params): void
  {
    $eventId = (int) $params['id'];
    $userId  = $this->request->user['id'];
    $role    = $this->request->user['role'];

    // Confirm the event exists
    $stmt = $this->db->prepare('SELECT organizer_id FROM events WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$eventId]);
    $event = $stmt->fetch();

    if (!$event) {
      Response::notFound('Event not found.');
    }

    // Organizers can only view bookings for their own events
    if ($role === Constants::ROLE_ORGANIZER && (int) $event['organizer_id'] !== $userId) {
      Response::forbidden('You can only view bookings for your own events.');
    }

    $stmt = $this->db->prepare("
            SELECT
                b.id,
                b.booking_number,
                b.quantity,
                b.unit_price,
                b.total_amount,
                b.payment_status,
                b.paid_at,
                b.refunded_at,
                b.created_at,
                COALESCE(b.guest_name,  u.name)  AS attendee_name,
                COALESCE(b.guest_email, u.email) AS attendee_email,
                tt.name AS ticket_type
            FROM bookings b
            LEFT JOIN users   u  ON u.id  = b.user_id
            JOIN ticket_types tt ON tt.id = b.ticket_type_id
            WHERE b.event_id       = ?
              AND b.payment_status = 'paid'
              AND b.deleted_at     IS NULL
            ORDER BY b.paid_at DESC
        ");
    $stmt->execute([$eventId]);

    Response::success(['bookings' => $stmt->fetchAll()]);
  }
}
