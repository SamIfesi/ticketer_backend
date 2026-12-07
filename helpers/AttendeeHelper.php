<?php

class AttendeeHelper
{
  /**
   * Validate the per-ticket name/email list sent by the frontend.
   * Returns [cleanList, errors]. Every field is optional; blanks fall back to the buyer.
   */
  public static function parse(mixed $raw, int $quantity): array
  {
    if ($raw === null || $raw === '') {
      return [[], []];
    }
    if (!is_array($raw)) {
      return [[], ['attendees' => 'Attendees must be a list.']];
    }

    $quantity = max(1, min(10, $quantity));
    $out      = [];
    $errors   = [];

    for ($i = 0; $i < $quantity; $i++) {
      $row   = is_array($raw[$i] ?? null) ? $raw[$i] : [];
      $name  = trim((string) ($row['name'] ?? ''));
      $email = strtolower(trim((string) ($row['email'] ?? '')));

      if ($name !== '' && (mb_strlen($name) < 2 || mb_strlen($name) > 150)) {
        $errors["attendees.$i.name"] = 'Name must be 2 to 150 characters.';
      }
      if ($email !== '' && (mb_strlen($email) > 200 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        $errors["attendees.$i.email"] = 'Enter a valid email address.';
      }

      $out[] = [
        'name'  => $name !== ''  ? $name  : null,
        'email' => $email !== '' ? $email : null,
      ];
    }

    return [$out, $errors];
  }

  /** Holder for ticket #$index (0-based), falling back field by field to the buyer. */
  public static function forTicket(?string $json, int $index, ?string $fallbackName, ?string $fallbackEmail): array
  {
    $list = $json ? json_decode($json, true) : null;
    $row  = is_array($list) && is_array($list[$index] ?? null) ? $list[$index] : [];

    return [
      'name'  => !empty($row['name'])  ? $row['name']  : $fallbackName,
      'email' => !empty($row['email']) ? $row['email'] : $fallbackEmail,
    ];
  }
}
