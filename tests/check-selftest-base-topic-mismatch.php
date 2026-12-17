<?php

declare(strict_types=1);

/**
 * Prüft am ECHTEN Splitter über den Kernel-Stub, dass der Selbsttest ein Base-Topic erkennt, das nicht zu dem von
 * `mqtt_statestream` passt, wenn die Meldungen trotzdem beim Splitter ankommen, und das richtige vorschlägt.
 *
 * Anlass: ein Anwender (t/142973 #431 bis #435, 16.12.2026). Im Splitter stand `homeassistant/statestream`, Home
 * Assistant veröffentlichte unter `homeassistant`, abonniert war `homeassistant/#`. Der Empfangsfilter des Splitters
 * prüft nur die erste Ebene, die Meldungen kamen also an, zählten aber nicht als statestream. Seit build 271/272
 * nehmen Device und Entity das Base-Topic des Splitters und bekamen keine Werte mehr. Der Selbsttest zeigte das
 * Base-Topic mit ✓ und nur die Warnung „andere MQTT-Meldungen kommen weiter an“.
 *
 * Fixture tests/fixtures/selftest_basis_topic_abweichend_20261216.json (Debug des Anwenders aus #312), dazu die
 * fremden Topics aus selftest_fremde_topics_20261114.json für die Gegenprobe.
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/selftest_basis_topic_abweichend_20261216.json'), true, 512, JSON_THROW_ON_ERROR);
$fremde = json_decode((string)file_get_contents(__DIR__ . '/fixtures/selftest_fremde_topics_20261114.json'), true, 512, JSON_THROW_ON_ERROR);

$neuerSplitter = static function (string $baseTopic): SplitterHarness {
    $splitter = neueFensterInstanz(SplitterHarness::class);
    $splitter->SetProperty('HAUrl', 'http://127.0.0.1:9');
    $splitter->SetProperty('HAToken', 'test');
    $splitter->SetProperty('MQTTBaseTopic', $baseTopic);
    $splitter->ApplyChanges();
    return $splitter;
};

$empfange = static function (SplitterHarness $ziel, string $topic, string $payload, bool $retain = false): void {
    neueAusfuehrung($ziel)->ReceiveData(json_encode([
        'DataID'           => HAIds::DATA_MQTT_RX,
        'PacketType'       => 3,
        'QualityOfService' => 0,
        'Retain'           => $retain,
        'Topic'            => $topic,
        'Payload'          => bin2hex($payload),
    ], JSON_THROW_ON_ERROR));
};

$haBase = (string)$fixture['base_topic_home_assistant'];
$splitterBase = (string)$fixture['base_topic_splitter'];

// ---- Teil 1: die Lage des Anwenders ----
$splitter = $neuerSplitter($splitterBase);
foreach ($fixture['statestream_meldungen'] as $meldung) {
    $empfange($splitter, $meldung['topic'], $meldung['payload']);
}
$bericht = neueAusfuehrung($splitter)->RunSelfTest();

pruefe(
    str_contains($bericht, 'mqtt_statestream arrives under "' . $haBase . '"'),
    'Der Selbsttest nennt das Base-Topic, unter dem statestream tatsächlich ankommt',
    $bericht
);
pruefe(
    str_contains($bericht, 'Enter "' . $haBase . '" as MQTT Base Topic'),
    'Der Selbsttest schlägt das passende Base-Topic vor',
    $bericht
);
pruefe(
    !str_contains($bericht, '✓ MQTT base topic: ' . $splitterBase),
    'Das abweichende Base-Topic erscheint nicht mehr als in Ordnung',
    $bericht
);
pruefe(
    preg_match('~^✗ [^\n]*mqtt_statestream arrives under~m', $bericht) === 1,
    'Die Abweichung zählt als Fehler',
    $bericht
);

// ---- Teil 2: Gegenprobe, dieselben Meldungen mit passendem Base-Topic ----
$richtig = $neuerSplitter($haBase);
foreach ($fixture['statestream_meldungen'] as $meldung) {
    $empfange($richtig, $meldung['topic'], $meldung['payload']);
}
$bericht = neueAusfuehrung($richtig)->RunSelfTest();
pruefe(
    str_contains($bericht, 'MQTT data received (') && !str_contains($bericht, 'mqtt_statestream arrives under'),
    'Mit passendem Base-Topic zählt statestream und es gibt keinen Vorschlag',
    $bericht
);
pruefe(
    str_contains($bericht, '✓ MQTT base topic: ' . $haBase),
    'Mit passendem Base-Topic bleibt die Zeile in Ordnung',
    $bericht
);

// ---- Teil 3: Der Anwender stellt das Base-Topic um ----
// Bis die erste Meldung unter dem neuen kommt, darf der alte Fund nicht gegen das neue Base-Topic sprechen.
$splitter->SetProperty('MQTTBaseTopic', $haBase);
$splitter->ApplyChanges();
$bericht = neueAusfuehrung($splitter)->RunSelfTest();
pruefe(
    !str_contains($bericht, 'mqtt_statestream arrives under'),
    'Nach dem Umstellen auf das vorgeschlagene Base-Topic verschwindet der Vorschlag',
    $bericht
);

// ---- Teil 4: Fremde Topics unter dem Base-Topic sind kein statestream unter anderem Base-Topic ----
// Discovery-Konfigurationen (…/config, auch mit node_id), die Startmeldung von HA und die Topics eines
// LinkTap-Gateways (keine HA-Domäne) liegen unter homeassistant/, mit homeassistant/statestream im Splitter
// erreichen sie ihn über den Empfangsfilter der ersten Ebene.
$gegenprobe = $neuerSplitter($splitterBase);
foreach ([...$fremde['fremde_meldungen'], ...$fremde['linktap_meldungen']] as $meldung) {
    $empfange($gegenprobe, $meldung['topic'], $meldung['payload']);
}
$bericht = neueAusfuehrung($gegenprobe)->RunSelfTest();
pruefe(
    !str_contains($bericht, 'mqtt_statestream arrives under'),
    'Discovery-Konfigurationen, Startmeldung und fremde Geräte lösen keinen Vorschlag aus',
    $bericht
);

// ---- Teil 5: Kosten im heißen Pfad ----
// Eine Discovery-Konfiguration unter dem passenden Base-Topic liest keinen Buffer zusätzlich; eine Meldung unter
// dem abweichenden höchstens zwei (letzte Meldung überhaupt, Fund).
$empfange($richtig, $fremde['fremde_meldungen'][1]['topic'], $fremde['fremde_meldungen'][1]['payload']);
SplitterHarness::$pufferLesungen = 0;
$empfange($richtig, $fremde['fremde_meldungen'][1]['topic'], $fremde['fremde_meldungen'][1]['payload']);
pruefe(
    SplitterHarness::$pufferLesungen <= 1,
    'Eine Discovery-Konfiguration liest höchstens einen Buffer',
    SplitterHarness::$pufferLesungen . ' GetBuffer'
);

$empfange($gegenprobe, $fixture['statestream_meldungen'][0]['topic'], $fixture['statestream_meldungen'][0]['payload']);
SplitterHarness::$pufferLesungen = 0;
$empfange($gegenprobe, $fixture['statestream_meldungen'][0]['topic'], $fixture['statestream_meldungen'][0]['payload']);
pruefe(
    SplitterHarness::$pufferLesungen <= 2,
    'Eine Meldung unter dem abweichenden Base-Topic liest höchstens zwei Buffer',
    SplitterHarness::$pufferLesungen . ' GetBuffer'
);

// Der letzte statestream-Empfang liegt $sekunden zurück, im Buffer wie im Attribut (statestream meldet nur Änderungen,
// fünf Minuten Stille sind laut Selbsttest normal).
$altern = static function (SplitterHarness $s, int $sekunden): void {
    $alt = time() - $sekunden;
    $teile = explode('|', $s->puffer('StatestreamSeen'));
    $teile[0] = (string)$alt;
    $teile[1] = (string)$alt;
    $s->rufe('SetBuffer', 'StatestreamSeen', implode('|', $teile));
    $s->attributSetzen('LastStatestreamMessage', $alt . '|' . $s->rufe('getNormalizedBaseTopic'));
};

// Die statestream-Topics des Anwenders unter einem anderen base_topic, so wie mqtt_statestream sie dann veröffentlicht
// (`<base_topic>/<domain>/<object_id>/state`). Angenommen: Von keiner Anlage liegt statestream unter einem
// mehrstufigen base_topic vor.
$umsetzen = static fn(string $topic, string $neueBasis): string => $neueBasis . substr($topic, strlen($haBase));

// ---- Teil 6: richtiges Base-Topic unterhalb von homeassistant, ein Gerät meldet unter homeassistant/<Domäne>/ ----
// Angenommen (Review 17.12.2026, Befund 1): Ein MQTT-Discovery-Gerät legt seinen Zustand unter dem Discovery-Präfix ab,
// in derselben Form wie statestream; die Topics des Anwenders stehen hier für die Form. statestream kam unter dem
// richtigen Base-Topic an und schweigt seit gut fünf Minuten. Bis zum Fix stand dann ein Fehler mit dem Rat, auf
// homeassistant umzustellen; danach hätten Device und Entity nichts mehr bekommen.
$geraet = $neuerSplitter($splitterBase);
foreach ($fixture['statestream_meldungen'] as $meldung) {
    $empfange($geraet, $umsetzen($meldung['topic'], $splitterBase), $meldung['payload'], true);
}
$altern($geraet, 1000);
$empfange($geraet, $fixture['statestream_meldungen'][0]['topic'], $fixture['statestream_meldungen'][0]['payload']);
$bericht = neueAusfuehrung($geraet)->RunSelfTest();
pruefe(
    !str_contains($bericht, 'mqtt_statestream arrives under'),
    'Kam statestream unter dem richtigen Base-Topic an, löst ein Gerät unter homeassistant/<Domäne>/ keinen Vorschlag aus',
    $bericht
);
pruefe(
    str_contains($bericht, '✓ MQTT base topic: ' . $splitterBase),
    'Die Zeile zum richtigen Base-Topic bleibt in Ordnung, auch wenn statestream gerade schweigt',
    $bericht
);

// ---- Teil 7: Der Anwender folgt der zweiten Option und stellt base_topic in Home Assistant um ----
// Angenommen (Review 17.12.2026, Befund 2): Die retained Topics unter dem alten base_topic bleiben am Broker liegen und
// kommen bei jedem Neuverbinden wieder, neben denen unter dem neuen. Danach schweigt statestream eine Weile. Bis zum
// Fix riet der Selbsttest dann, die Korrektur zurückzunehmen.
$umgestellt = $neuerSplitter($splitterBase);
foreach ($fixture['statestream_meldungen'] as $meldung) {
    $empfange($umgestellt, $meldung['topic'], $meldung['payload'], true);
    $empfange($umgestellt, $umsetzen($meldung['topic'], $splitterBase), $meldung['payload'], true);
}
$altern($umgestellt, 1000);
foreach ($fixture['statestream_meldungen'] as $meldung) {
    $empfange($umgestellt, $meldung['topic'], $meldung['payload'], true);
}
$bericht = neueAusfuehrung($umgestellt)->RunSelfTest();
pruefe(
    !str_contains($bericht, 'mqtt_statestream arrives under'),
    'Alte retained Topics unter dem früheren base_topic lösen keinen Vorschlag aus, wenn statestream unter dem neuen ankommt',
    $bericht
);

// ---- Teil 8: Lage des Anwenders mit altem Empfang aus dem Attribut ----
// Sein Selbsttest zeigte „Letzte Daten von mqtt_statestream um 2026-11-28 14:44:01“: Das Attribut kennt einen alten
// Empfang unter seinem Base-Topic, seit dem Neustart kam dort nichts. Der Fix darf den Hinweis dann nicht unterdrücken.
$anwender = $neuerSplitter($splitterBase);
$anwender->attributSetzen('LastStatestreamMessage', strtotime('2026-11-28 14:44:01') . '|' . $splitterBase);
foreach ($fixture['statestream_meldungen'] as $meldung) {
    $empfange($anwender, $meldung['topic'], $meldung['payload']);
}
$bericht = neueAusfuehrung($anwender)->RunSelfTest();
pruefe(
    preg_match('~^✗ [^\n]*mqtt_statestream arrives under "' . preg_quote($haBase, '~') . '"~m', $bericht) === 1,
    'Ein alter Empfang aus dem Attribut verhindert den Hinweis nicht',
    $bericht
);

ergebnis();
