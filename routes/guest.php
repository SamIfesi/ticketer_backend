<?php

// GUEST CHECKOUT — no login. The guest_token (64 hex chars) is the secret.
$router->post('/api/guest/bookings',        [BookingController::class,     'store']);
$router->post('/api/guest/bookings/verify', [GuestTicketController::class, 'verify']);
$router->get('/api/guest/tickets/:token',   [GuestTicketController::class, 'show']);
