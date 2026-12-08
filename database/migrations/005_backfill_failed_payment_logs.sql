-- Backfill: bookings the reconciliation worker marked 'failed' before it started
-- logging 'payment_failed' to transaction_logs. Without this row the Transactions
-- pages keep showing them as "Initiated". Safe to re-run: NOT EXISTS skips any
-- booking that already has a payment_failed row.
INSERT INTO transaction_logs
  (booking_id, user_id, event_id, organizer_id, type, amount, currency,
   paystack_reference, paystack_status, quantity, unit_price,
   ticket_type_name, event_title, note, created_at)
SELECT b.id, b.user_id, b.event_id, e.organizer_id, 'payment_failed', 0.00, 'NGN',
       b.paystack_reference, 'failed', b.quantity, b.unit_price,
       tt.name, e.title, 'Payment not completed (backfilled).', b.updated_at
FROM bookings b
JOIN events e        ON e.id  = b.event_id
JOIN ticket_types tt ON tt.id = b.ticket_type_id
WHERE b.payment_status = 'failed'
  AND b.deleted_at IS NULL
  AND NOT EXISTS (
    SELECT 1 FROM transaction_logs tl
    WHERE tl.booking_id = b.id AND tl.type = 'payment_failed'
  );