<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/trips.php';

// Served as a plain-text "file" so an AI assistant (or a person) can read the
// exact itinerary import format and structure its suggestions accordingly.
header('Content-Type: text/plain; charset=utf-8');

$types = implode(', ', womgo_item_types());
$modes = implode(', ', womgo_transport_modes());
$currencies = implode(', ', womgo_price_currencies());

echo <<<TXT
womgo itinerary import format
=============================

Return a JSON array of itinerary items (or a JSON object with an "items"
array). Each item is a JSON object using the fields below.

Fields
------
title             (required) Short name of the item.
type             One of: {$types}. Defaults to "activity".
date             Day of the item as YYYY-MM-DD.
time             Start time as HH:MM (24-hour).
end_date         Check-out date for "accommodation" items (YYYY-MM-DD).
duration_minutes Length in minutes (ignored for accommodation).
transport_mode   Required when type is "transport". One of: {$modes}.
flight_number    For flights, e.g. DE6632.
location         Address or place name.
notes            Free-text notes.
price_amount     Optional price as a number, e.g. 49.50.
price_currency   Optional ISO currency code when price_amount is set. One of: {$currencies}.

Rules
-----
- Use only the allowed "type" and "transport_mode" values listed above.
- Dates must be ISO format YYYY-MM-DD; times must be 24-hour HH:MM.
- Use "restaurant" for places to eat and drink, "accommodation" for places
  to sleep, and "activity" for things to do.
- Return ONLY the JSON (no commentary, no Markdown code fences) so it can be
  pasted straight into the womgo import box.

Example
-------
[
  {
    "type": "transport",
    "transport_mode": "flight",
    "flight_number": "DE6632",
    "title": "Flight to Lisbon",
    "date": "2026-07-01",
    "time": "09:40",
    "duration_minutes": 165,
    "location": "Copenhagen Airport (CPH)",
    "notes": "Seats 14A/14B. Boarding 09:00."
  },
  {
    "type": "accommodation",
    "title": "Hotel Bairro Alto",
    "date": "2026-07-01",
    "end_date": "2026-07-04",
    "location": "Praca Luis de Camoes 2, Lisbon"
  },
  {
    "type": "restaurant",
    "title": "Dinner at Time Out Market",
    "date": "2026-07-01",
    "time": "19:30"
  },
  {
    "type": "activity",
    "title": "Tram 28 sightseeing",
    "date": "2026-07-02",
    "time": "10:00",
    "duration_minutes": 90
  }
]

TXT;
