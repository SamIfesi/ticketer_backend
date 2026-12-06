-- Backfill: free (₦0) bookings that were issued without any transaction_logs
-- entry. Adds a 'free_ticket' row so they show as a green "Free" entry in the
-- Transactions pages. Safe to re-run: NOT EXISTS skips bookings that already
-- have a free_ticket / payment_confirmed / force_payment row.
INSERT INTO transaction_logs
  (booking_id, user_id, event_id, organizer_id, type, amount, currency,
   paystack_reference, paystack_status, quantity, unit_price,
   ticket_type_name, event_title, note, created_at)
SELECT b.id, b.user_id, b.event_id, e.organizer_id, 'free_ticket', 0.00, 'NGN',
       NULL, NULL, b.quantity, 0.00,
       tt.name, e.title, 'Free ticket issued. No payment required.',
       COALESCE(b.paid_at, b.created_at)
FROM bookings b
JOIN events e        ON e.id  = b.event_id
JOIN ticket_types tt ON tt.id = b.ticket_type_id
WHERE b.total_amount = 0
  AND b.payment_status = 'paid'
  AND b.deleted_at IS NULL
  AND NOT EXISTS (
    SELECT 1 FROM transaction_logs tl
    WHERE tl.booking_id = b.id
      AND tl.type IN ('free_ticket', 'payment_confirmed', 'force_payment')
  );