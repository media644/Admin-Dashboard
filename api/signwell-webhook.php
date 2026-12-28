<?php
/* SignWell's messages about agreements. Their signature covers only the kind of event and
   its time, so nothing else in them is believed: the document's status, and the signed
   copy, are always asked from SignWell itself (agreement_check). */
require __DIR__ . '/../app/api.php';

if (!is_post()) fail('Use POST.', 405);
$event = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($event) || !signwell_event_genuine($event)) fail('Not a genuine SignWell message.', 400);
$id = (string) ($event['data']['object']['id'] ?? '');
$a = $id === '' ? null : row('SELECT * FROM agreements WHERE provider_id = ?', [$id]);
if ($a) agreement_check($a);
json_out(['ok' => true]);
