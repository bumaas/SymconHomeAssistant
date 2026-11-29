<?php

declare(strict_types=1);

/**
 * Prüft am ECHTEN Modul (Home Assistant MQTT Discovery Device) über den Kernel-Stub: Ist ein Licht aus, steht seine
 * Helligkeit auf 0, wie bei der klassischen Bridge und in der Anzeige von Home Assistant. Die letzte Helligkeit merkt
 * sich das Gerät getrennt von der Variable, damit Einschalten sie wieder sendet und zeigt.
 *
 * Anlass: ein Anwender, Forum t/142973 #405 und #406 (28.11.2026), Fibaro FGD212 an Z-Wave JS UI. Zog er den
 * Schieber der Helligkeit auf 0, ging das Licht aus und der Schieber sprang auf den alten Wert zurück. Sein Debug
 * zeigt den Ablauf: Helligkeit 96 gesendet, currentValue 96 gemeldet, OFF gesendet, currentValue 0 gemeldet. Bis
 * build 264 überging die Helligkeit die 0 und behielt den letzten Wert.
 *
 * Fixtures (alle aus Anwender-Bundles, neutralisiert):
 * - discovery_zwavejs_20261125.json, Qubino Flush Dimmer Plus. Zustand und Helligkeit am selben Topic wie beim
 *   Fibaro des Anlasses; die Meldungen sind die echte currentValue-Meldung des Bundles mit den Werten aus dem Debug.
 * - discovery_awtrix_20260513.json, Licht „Matrix“ mit getrennten Topics für Zustand und Helligkeit.
 * - ha_mqtt_discovery_bundle_zigbee2mqtt_light_current_v2.json, Lampe im JSON-Schema. Zigbee2MQTT meldet die
 *   Helligkeit auch bei „aus“ mit (dort {"state":"OFF","brightness":152}).
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

DiscoveryDeviceHarness::$parentAktiv = true;

/** Ein Gerät an eigenem Splitter aus den Ankündigungen und zwischengespeicherten Meldungen eines Bundles. */
function lichtInstanz(array $configs, array $topicPayloads, string $deviceId, bool $emulieren = false, bool $expertenDebug = false): DiscoveryDeviceHarness
{
    DiscoveryDeviceHarness::$splitterAntwort = [
        'Items'            => $configs,
        'Count'            => count($configs),
        'DiscoveryPrefix'  => 'homeassistant',
        'SessionStartedAt' => time() - 3600,
    ];
    DiscoveryDeviceHarness::$topicPayloadAntwort = ['Items' => $topicPayloads];
    $splitter = neueFensterInstanz(DiscoverySplitterHarness::class);
    $geraet = neueFensterInstanz(DiscoveryDeviceHarness::class);
    IPS_ConnectInstance($geraet->id(), $splitter->id());
    $geraet->SetProperty('DeviceID', $deviceId);
    $geraet->SetProperty('EmulateStatus', $emulieren);
    $geraet->SetProperty('EnableExpertDebug', $expertenDebug);
    neueAusfuehrung($geraet)->ApplyChanges();
    return $geraet;
}

/** @return array<string, int> Ident => Variablen-ID */
function variablenNachIdent(int $instanz): array
{
    $ergebnis = [];
    foreach (IPS_GetChildrenIDs($instanz) as $id) {
        if (IPS_VariableExists($id)) {
            $ergebnis[IPS_GetObject($id)['ObjectIdent']] = $id;
        }
    }
    return $ergebnis;
}

/** @return array{0: string, 1: string} Ident der Hauptvariable des Lichts und Ident seiner Helligkeit */
function lichtIdents(int $instanz): array
{
    $idents = array_keys(variablenNachIdent($instanz));
    $helligkeit = array_find($idents, static fn(string $i): bool => str_starts_with($i, 'light_') && str_ends_with($i, 'brightness')) ?? '';
    $licht = '';
    foreach ($idents as $ident) {
        if ($ident !== $helligkeit && str_starts_with($ident, 'light_') && str_starts_with($helligkeit, $ident) && strlen($ident) > strlen($licht)) {
            $licht = $ident;
        }
    }
    return [$licht, $helligkeit];
}

function melde(DiscoveryDeviceHarness $g, string $topic, string $payload): void
{
    neueAusfuehrung($g)->ReceiveData(json_encode(['Topic' => $topic, 'Payload' => bin2hex($payload)], JSON_THROW_ON_ERROR));
}

/** @return list<array{Topic: string, Payload: string}> */
function schalte(DiscoveryDeviceHarness $g, string $ident, mixed $wert): array
{
    DiscoveryDeviceHarness::$mqttSendungen = [];
    neueAusfuehrung($g)->RequestAction($ident, $wert);
    return DiscoveryDeviceHarness::$mqttSendungen;
}

/** @return array{0: mixed, 1: mixed} Zustand und Helligkeit */
function stand(DiscoveryDeviceHarness $g, string $licht, string $helligkeit): array
{
    $vars = variablenNachIdent($g->id());
    return [isset($vars[$licht]) ? GetValue($vars[$licht]) : null, isset($vars[$helligkeit]) ? GetValue($vars[$helligkeit]) : null];
}

$zeige = static fn(mixed $wert): string => json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// === Z-Wave JS UI: Zustand und Helligkeit am selben Topic (currentValue, 0…99), on_command_type brightness.
$zwave = json_decode((string)file_get_contents(__DIR__ . '/fixtures/discovery_zwavejs_20261125.json'), true, 512, JSON_THROW_ON_ERROR);
const DIMMER = 'Z-Wave-JS/Raum/Bild/switch_multilevel/endpoint_0/';
const ZWAVE_GERAET = 'zwavejs2mqtt_0x00000001_node23';

/** Die echte currentValue-Meldung aus dem Bundle mit anderem Wert. */
function dimmerMeldung(array $zwave, int $wert): string
{
    $roh = array_find($zwave['topic_payloads'], static fn(array $p): bool => $p['topic'] === DIMMER . 'currentValue')['payload'];
    $json = json_decode($roh, true, 512, JSON_THROW_ON_ERROR);
    $json['value'] = $wert;
    return json_encode($json, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Die zwischengespeicherten Meldungen des Bundles, der Dimmer dabei mit einem bestimmten Wert. */
function zwaveMeldungen(array $zwave, int $dimmerWert): array
{
    $meldungen = $zwave['topic_payloads'];
    foreach ($meldungen as $nr => $eintrag) {
        if ($eintrag['topic'] === DIMMER . 'currentValue') {
            $meldungen[$nr]['payload'] = dimmerMeldung($zwave, $dimmerWert);
        }
    }
    return $meldungen;
}

// --- Teil 1: Der Ablauf aus dem Debug des Anlasses. 96 von 99 heißt an mit Helligkeit 247, 0 heißt aus.
$bild = lichtInstanz($zwave['discovery_configs'], zwaveMeldungen($zwave, 0), ZWAVE_GERAET);
[$dimmer, $dimmerHelligkeit] = lichtIdents($bild->id());
pruefe($dimmer !== '' && $dimmerHelligkeit !== '', 'Z-Wave: Dimmer und Helligkeit angelegt', $zeige(array_keys(variablenNachIdent($bild->id()))));

melde($bild, DIMMER . 'currentValue', dimmerMeldung($zwave, 96));
pruefe(stand($bild, $dimmer, $dimmerHelligkeit) === [true, 247], 'Z-Wave: Wert 96 heißt an mit Helligkeit 247', $zeige(stand($bild, $dimmer, $dimmerHelligkeit)));
melde($bild, DIMMER . 'currentValue', dimmerMeldung($zwave, 0));
pruefe(stand($bild, $dimmer, $dimmerHelligkeit) === [false, 0], 'Z-Wave: Wert 0 heißt aus, die Helligkeit steht auf 0', $zeige(stand($bild, $dimmer, $dimmerHelligkeit)));

// --- Teil 2: Einschalten sendet wie HA die zuletzt bekannte Helligkeit (247 von 255 sind 96 von 99), obwohl die
// Variable jetzt auf 0 steht. Ohne „Status emulieren“ ändert sich die Anzeige erst mit der Meldung des Dimmers.
$s = schalte($bild, $dimmer, true);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => '96']], 'Z-Wave: Einschalten sendet die gemerkte Helligkeit (96)', $zeige($s));
pruefe(stand($bild, $dimmer, $dimmerHelligkeit) === [false, 0], 'Z-Wave: ohne Meldung des Dimmers bleibt die Anzeige aus', $zeige(stand($bild, $dimmer, $dimmerHelligkeit)));
melde($bild, DIMMER . 'currentValue', dimmerMeldung($zwave, 50));
pruefe(stand($bild, $dimmer, $dimmerHelligkeit) === [true, 129], 'Z-Wave: Wert 50 heißt an mit Helligkeit 129', $zeige(stand($bild, $dimmer, $dimmerHelligkeit)));

// --- Teil 3: Schieber auf 0 sendet OFF. Die Anzeige folgt der Meldung des Dimmers, danach sendet Einschalten die 50.
$s = schalte($bild, $dimmerHelligkeit, 0);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => 'OFF']], 'Z-Wave: Helligkeit 0 sendet OFF', $zeige($s));
melde($bild, DIMMER . 'currentValue', dimmerMeldung($zwave, 0));
pruefe(stand($bild, $dimmer, $dimmerHelligkeit) === [false, 0], 'Z-Wave: nach dem Ausschalten steht die Helligkeit auf 0', $zeige(stand($bild, $dimmer, $dimmerHelligkeit)));
$s = schalte($bild, $dimmer, true);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => '50']], 'Z-Wave: Einschalten sendet danach die 50', $zeige($s));

// --- Teil 4: Ein Licht, das noch nie an war, schaltet wie in HA mit voller Helligkeit ein (255, hier 99 von 99).
$nie = lichtInstanz($zwave['discovery_configs'], zwaveMeldungen($zwave, 0), ZWAVE_GERAET);
pruefe(stand($nie, $dimmer, $dimmerHelligkeit) === [false, 0], 'Z-Wave, nie an: aus mit Helligkeit 0', $zeige(stand($nie, $dimmer, $dimmerHelligkeit)));
$s = schalte($nie, $dimmer, true);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => '99']], 'Z-Wave, nie an: Einschalten sendet 99', $zeige($s));

// --- Teil 5: Bestand nach dem Update. Bis build 264 stand die letzte Helligkeit nur in der Variable, gemerkt ist
// noch nichts (hier: Buffer verworfen). Beim ersten Ausschalten darf sie nicht verloren gehen.
$bestand = lichtInstanz($zwave['discovery_configs'], zwaveMeldungen($zwave, 0), ZWAVE_GERAET);
melde($bestand, DIMMER . 'currentValue', dimmerMeldung($zwave, 96));
$bestand->pufferVerwerfen();
melde($bestand, DIMMER . 'currentValue', dimmerMeldung($zwave, 0));
pruefe(stand($bestand, $dimmer, $dimmerHelligkeit) === [false, 0], 'Bestand: Wert 0 stellt die Helligkeit auf 0', $zeige(stand($bestand, $dimmer, $dimmerHelligkeit)));
$s = schalte($bestand, $dimmer, true);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => '96']], 'Bestand: Einschalten sendet die Helligkeit von vor dem Update (96)', $zeige($s));

// --- Teil 6: Mit „Status emulieren“ folgt die Anzeige dem Schalten sofort.
$emuliert = lichtInstanz($zwave['discovery_configs'], zwaveMeldungen($zwave, 0), ZWAVE_GERAET, true);
$s = schalte($emuliert, $dimmerHelligkeit, 128);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => '50']], 'Emuliert: Helligkeit 128 geht als 50 hinaus', $zeige($s));
pruefe(stand($emuliert, $dimmer, $dimmerHelligkeit) === [true, 128], 'Emuliert: an mit Helligkeit 128', $zeige(stand($emuliert, $dimmer, $dimmerHelligkeit)));
schalte($emuliert, $dimmerHelligkeit, 0);
pruefe(stand($emuliert, $dimmer, $dimmerHelligkeit) === [false, 0], 'Emuliert: Helligkeit 0 schaltet aus, die Helligkeit steht auf 0', $zeige(stand($emuliert, $dimmer, $dimmerHelligkeit)));
$s = schalte($emuliert, $dimmer, true);
pruefe($s === [['Topic' => DIMMER . 'targetValue/set', 'Payload' => '50']], 'Emuliert: Einschalten sendet die gemerkte Helligkeit (50)', $zeige($s));
pruefe(stand($emuliert, $dimmer, $dimmerHelligkeit) === [true, 128], 'Emuliert: nach dem Einschalten wieder Helligkeit 128', $zeige(stand($emuliert, $dimmer, $dimmerHelligkeit)));
schalte($emuliert, $dimmer, false);
pruefe(stand($emuliert, $dimmer, $dimmerHelligkeit) === [false, 0], 'Emuliert: Ausschalten stellt die Helligkeit auf 0', $zeige(stand($emuliert, $dimmer, $dimmerHelligkeit)));

// --- Teil 7: Das erweiterte Debug zeigt die 0 als geschriebenen Wert, einmal je Wechsel.
$mitDebug = lichtInstanz($zwave['discovery_configs'], zwaveMeldungen($zwave, 0), ZWAVE_GERAET, false, true);
melde($mitDebug, DIMMER . 'currentValue', dimmerMeldung($zwave, 96));
$nullZeilen = static function (DiscoveryDeviceHarness $g, string $ident): int {
    $suche = 'Wert gesetzt | ' . json_encode(['Ident' => $ident, 'Value' => 0], JSON_THROW_ON_ERROR);
    return count(array_filter(IPS\DebugServer::getDebugMessages($g->id()), static fn(array $z): bool => $z['Data'] === $suche));
};
$vorher = $nullZeilen($mitDebug, $dimmerHelligkeit);
melde($mitDebug, DIMMER . 'currentValue', dimmerMeldung($zwave, 0));
pruefe($nullZeilen($mitDebug, $dimmerHelligkeit) - $vorher === 1, 'Debug: „Wert gesetzt“ mit Helligkeit 0 beim Ausschalten',
    (string)($nullZeilen($mitDebug, $dimmerHelligkeit) - $vorher));
melde($mitDebug, DIMMER . 'currentValue', dimmerMeldung($zwave, 0));
pruefe($nullZeilen($mitDebug, $dimmerHelligkeit) - $vorher === 1, 'Debug: eine weitere Meldung 0 schreibt die Helligkeit nicht noch einmal',
    (string)($nullZeilen($mitDebug, $dimmerHelligkeit) - $vorher));

// === AWTRIX: Zustand (stat_t) und Helligkeit (bri_stat_t) kommen auf getrennten Topics, on_command_type „last“.
// Im Bundle ist die Matrix aus, die Helligkeit meldet 14.
$awtrix = json_decode((string)file_get_contents(__DIR__ . '/fixtures/discovery_awtrix_20260513.json'), true, 512, JSON_THROW_ON_ERROR);
const MATRIX = 'awtrix_test/aabbcc000001/000001_mat/';

// --- Teil 8: Aus heißt Helligkeit 0, auch wenn das Gerät eine Helligkeit meldet. Die Variable ist trotzdem
// geschrieben (kein „01.01.1970“). Mit dem Einschalten erscheint die zuletzt gemeldete Helligkeit.
$matrixGeraet = lichtInstanz($awtrix['discovery_configs'], $awtrix['topic_payloads'], 'aabbcc000001');
$awtrixVars = variablenNachIdent($matrixGeraet->id());
$matrix = (string)array_find(array_keys($awtrixVars), static fn(string $i): bool => IPS_GetName($awtrixVars[$i]) === 'Matrix');
$matrixHelligkeit = (string)array_find(array_keys($awtrixVars), static fn(string $i): bool => $i !== $matrix && str_starts_with($i, $matrix) && str_ends_with($i, 'brightness'));
pruefe($matrix !== '' && $matrixHelligkeit !== '', 'AWTRIX: Matrix und Helligkeit angelegt', $zeige(array_keys($awtrixVars)));
pruefe(stand($matrixGeraet, $matrix, $matrixHelligkeit) === [false, 0], 'AWTRIX: aus mit Helligkeit 0, obwohl bri_stat_t 14 meldet',
    $zeige(stand($matrixGeraet, $matrix, $matrixHelligkeit)));
pruefe(IPS_GetVariable($awtrixVars[$matrixHelligkeit])['VariableUpdated'] > 0, 'AWTRIX: die Helligkeit ist geschrieben');
melde($matrixGeraet, MATRIX . 'stat_t', 'ON');
pruefe(stand($matrixGeraet, $matrix, $matrixHelligkeit) === [true, 14], 'AWTRIX: ON zeigt die gemeldete Helligkeit 14', $zeige(stand($matrixGeraet, $matrix, $matrixHelligkeit)));

// --- Teil 9: Eine Helligkeit, die bei ausgeschaltetem Licht gemeldet wird, merkt sich das Gerät nur.
melde($matrixGeraet, MATRIX . 'stat_t', 'OFF');
pruefe(stand($matrixGeraet, $matrix, $matrixHelligkeit) === [false, 0], 'AWTRIX: OFF stellt die Helligkeit auf 0', $zeige(stand($matrixGeraet, $matrix, $matrixHelligkeit)));
melde($matrixGeraet, MATRIX . 'bri_stat_t', '200');
pruefe(stand($matrixGeraet, $matrix, $matrixHelligkeit) === [false, 0], 'AWTRIX: Helligkeit 200 bei „aus“ bleibt in der Anzeige 0', $zeige(stand($matrixGeraet, $matrix, $matrixHelligkeit)));
melde($matrixGeraet, MATRIX . 'stat_t', 'ON');
pruefe(stand($matrixGeraet, $matrix, $matrixHelligkeit) === [true, 200], 'AWTRIX: ON zeigt danach die 200', $zeige(stand($matrixGeraet, $matrix, $matrixHelligkeit)));
melde($matrixGeraet, MATRIX . 'bri_stat_t', '120');
pruefe(stand($matrixGeraet, $matrix, $matrixHelligkeit) === [true, 120], 'AWTRIX: Helligkeit 120 bei „an“ wird gezeigt', $zeige(stand($matrixGeraet, $matrix, $matrixHelligkeit)));

// === Zigbee2MQTT, JSON-Schema: Zustand und Helligkeit stehen im selben JSON, die Helligkeit auch bei „aus“.
$z2m = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ha_mqtt_discovery_bundle_zigbee2mqtt_light_current_v2.json'), true, 512, JSON_THROW_ON_ERROR);
const LAMPE = 'zigbee2mqtt/light_fixture_001';
$lampenConfigs = array_values(array_filter($z2m['discovery_configs'], static fn(array $r): bool => str_contains((string)$r['topic'], '/device_001/')));
$lampeAus = (string)array_find($z2m['topic_payloads'], static fn(array $p): bool => $p['topic'] === LAMPE)['payload'];

/** Die echte Meldung der Lampe aus dem Bundle mit anderem Zustand und anderer Helligkeit (null = Feld fehlt). */
function lampenMeldung(string $roh, string $zustand, ?int $helligkeit): string
{
    $json = json_decode($roh, true, 512, JSON_THROW_ON_ERROR);
    $json['state'] = $zustand;
    if ($helligkeit === null) {
        unset($json['brightness']);
    } else {
        $json['brightness'] = $helligkeit;
    }
    return json_encode($json, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

// --- Teil 10: Die Meldung des Bundles ({"state":"OFF","brightness":152}) heißt aus mit Helligkeit 0.
$lampe = lichtInstanz($lampenConfigs, $z2m['topic_payloads'], 'zigbee2mqtt_device_001');
// Die Lampe ist die einzige Entität des Geräts, ihre Idents tragen deshalb keinen Namen der Entität.
[$lampenLicht, $lampenHelligkeit] = ['light_status', 'light_brightness'];
$lampenVars = variablenNachIdent($lampe->id());
pruefe(isset($lampenVars[$lampenLicht], $lampenVars[$lampenHelligkeit]), 'Zigbee2MQTT: Lampe und Helligkeit angelegt', $zeige(array_keys($lampenVars)));
pruefe(json_decode($lampeAus, true)['state'] === 'OFF' && json_decode($lampeAus, true)['brightness'] === 152, 'Fixture: Lampe aus mit brightness 152', $lampeAus);
pruefe(stand($lampe, $lampenLicht, $lampenHelligkeit) === [false, 0], 'Zigbee2MQTT: aus mit Helligkeit 0, obwohl das JSON 152 nennt',
    $zeige(stand($lampe, $lampenLicht, $lampenHelligkeit)));
pruefe(IPS_GetVariable(variablenNachIdent($lampe->id())[$lampenHelligkeit])['VariableUpdated'] > 0, 'Zigbee2MQTT: die Helligkeit ist geschrieben');

// --- Teil 11: An zeigt die Helligkeit aus dem JSON, aus wieder 0.
melde($lampe, LAMPE, lampenMeldung($lampeAus, 'ON', 152));
pruefe(stand($lampe, $lampenLicht, $lampenHelligkeit) === [true, 152], 'Zigbee2MQTT: ON mit brightness 152', $zeige(stand($lampe, $lampenLicht, $lampenHelligkeit)));
melde($lampe, LAMPE, lampenMeldung($lampeAus, 'ON', 80));
pruefe(stand($lampe, $lampenLicht, $lampenHelligkeit) === [true, 80], 'Zigbee2MQTT: ON mit brightness 80', $zeige(stand($lampe, $lampenLicht, $lampenHelligkeit)));
melde($lampe, LAMPE, lampenMeldung($lampeAus, 'OFF', 80));
pruefe(stand($lampe, $lampenLicht, $lampenHelligkeit) === [false, 0], 'Zigbee2MQTT: OFF mit brightness 80 stellt die Helligkeit auf 0', $zeige(stand($lampe, $lampenLicht, $lampenHelligkeit)));

// --- Teil 12 (angenommen, kein Mitschnitt): Meldet eine Lampe beim Einschalten keine Helligkeit, zeigt das Gerät die
// zuletzt bekannte.
melde($lampe, LAMPE, lampenMeldung($lampeAus, 'ON', null));
pruefe(stand($lampe, $lampenLicht, $lampenHelligkeit) === [true, 80], 'Zigbee2MQTT: ON ohne brightness zeigt die gemerkte 80', $zeige(stand($lampe, $lampenLicht, $lampenHelligkeit)));

// --- Teil 13: Einschalten sendet im JSON-Schema weiter nur den Zustand, die Lampe kennt ihre Helligkeit selbst.
melde($lampe, LAMPE, lampenMeldung($lampeAus, 'OFF', 80));
$s = schalte($lampe, $lampenLicht, true);
pruefe(count($s) === 1 && $s[0]['Topic'] === LAMPE . '/set' && json_decode($s[0]['Payload'], true) === ['state' => 'ON'], 'Zigbee2MQTT: Einschalten sendet nur {"state":"ON"}', $zeige($s));

ergebnis();
