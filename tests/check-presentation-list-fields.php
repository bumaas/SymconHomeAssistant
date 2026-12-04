<?php

declare(strict_types=1);

/**
 * Prüft an den ECHTEN Modulen über den Kernel-Stub, dass jede Liste in einer Darstellung (OPTIONS, INTERVALS …)
 * je Eintrag nur Felder trägt, die die Darstellung für diesen Variablentyp kennt.
 *
 * Anlass: ein Anwender, Forum t/142973 #419 (03.12.2026). Symcon 10.0 schreibt beim Start je betroffener Variable
 * „Entry in parameter OPTIONS includes unknown sub-parameters“ ins Meldungsfenster. Am nuc nachgestellt (02.12.2026,
 * Start unter 10.0): vier Meldungen an einem Gerät mit vier Cover-Entitäten ohne Position (Fenster, Ladeklappe,
 * zwei Kofferräume). Deren Aufzählung trug je Option vier Felder, die es dort nicht gibt (ContentColorActive,
 * ContentColorValue, ColorDisplay, ContentColorDisplay). Der Kernel speichert die Darstellung ohne diese Felder,
 * die Variablen arbeiten also, es bleibt die Meldung bei jedem Übernehmen.
 *
 * Der Kernel-Stub prüft die Felder nicht. Maßstab ist deshalb die Feldliste des Kernels selbst:
 * tests/fixtures/presentation_list_fields_20261204.json (siehe dort „quelle“).
 *
 * Geräte: tests/fixtures/naming_collisions_20261003.json (klassische Bridge, darunter das Gerät mit den vier
 * Covern) und die Discovery-Bundles discovery_*.json (MQTT Discovery).
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

$schema = json_decode((string)file_get_contents(__DIR__ . '/fixtures/presentation_list_fields_20261204.json'), true, 512, JSON_THROW_ON_ERROR)['darstellungen'];

/**
 * Felder, die der Kernel in den Listen einer Darstellung nicht kennt.
 *
 * @return array<string, list<string>> Listenparameter => fremde Felder; leer, wenn alles passt
 */
function fremdeListenfelder(array $darstellung, int $variablenTyp, array $schema): array
{
    $fremd = [];
    foreach ($schema[$darstellung['PRESENTATION'] ?? ''] ['listen'] ?? [] as $liste) {
        $wert = $darstellung[$liste['parameter']] ?? null;
        if (!is_string($wert) || ($liste['typen'] !== null && !in_array($variablenTyp, $liste['typen'], true))) {
            continue;
        }
        $felder = [];
        foreach (json_decode($wert, true, 512, JSON_THROW_ON_ERROR) as $eintrag) {
            $felder += array_diff_key($eintrag, array_flip($liste['felder']));
        }
        if ($felder !== []) {
            $fremd[$liste['parameter']] = array_keys($felder);
        }
    }
    return $fremd;
}

/** @return array<string, array{typ: int, darstellung: array}> Ident => Typ und Darstellung jeder Variable der Instanz */
function darstellungenDer(int $instanz): array
{
    $ergebnis = [];
    foreach (IPS_GetChildrenIDs($instanz) as $id) {
        if (!IPS_VariableExists($id)) {
            continue;
        }
        $variable = IPS_GetVariable($id);
        $ergebnis[IPS_GetObject($id)['ObjectIdent']] = ['typ' => $variable['VariableType'], 'darstellung' => $variable['VariablePresentation']];
    }
    ksort($ergebnis);
    return $ergebnis;
}

/** Prüft jede Variable der Instanz mit einer Liste in der Darstellung; liefert, wie viele das waren. */
function pruefeInstanz(string $geraet, int $instanz, array $schema): int
{
    $mitListe = 0;
    foreach (darstellungenDer($instanz) as $ident => $variable) {
        $parameter = array_column($schema[$variable['darstellung']['PRESENTATION'] ?? '']['listen'] ?? [], 'parameter');
        if (array_intersect_key($variable['darstellung'], array_flip($parameter)) === []) {
            continue;
        }
        $mitListe++;
        $fremd = fremdeListenfelder($variable['darstellung'], $variable['typ'], $schema);
        pruefe($fremd === [], "$geraet: $ident trägt nur bekannte Listenfelder", json_encode($fremd), true);
    }
    return $mitListe;
}

// --- Gegenprobe des Prüfers an den Darstellungen, die der Kernel selbst als Vorgabe nennt (IPS_GetPresentation,
// „default“ von OPTIONS, nuc 04.12.2026), und an der Aufzählung, die er am nuc abgelehnt hat.
$vorgabeAufzaehlung = ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
    'OPTIONS' => '[{"Value": "cool", "Caption": "Cool", "IconValue": "", "IconActive": false, "Color": 3442154}]'];
$vorgabeWertanzeige = ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
    'OPTIONS' => '[{"Value": false, "Caption": "Off", "IconValue": "", "IconActive": false, "ColorActive": true, "ColorValue": 16077123, "ContentColorActive": false}]'];
pruefe(fremdeListenfelder($vorgabeAufzaehlung, VARIABLETYPE_STRING, $schema) === [], 'Prüfer: Vorgabe des Kernels für die Aufzählung besteht');
pruefe(fremdeListenfelder($vorgabeWertanzeige, VARIABLETYPE_BOOLEAN, $schema) === [], 'Prüfer: Vorgabe des Kernels für die Wertanzeige besteht');
$abgelehnt = ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
    'OPTIONS' => '[{"Value":"open","Caption":"Offen","IconActive":false,"IconValue":"","Color":-1,"ContentColorActive":false,"ContentColorValue":-1,"ColorDisplay":-1,"ContentColorDisplay":-1}]'];
pruefe(fremdeListenfelder($abgelehnt, VARIABLETYPE_STRING, $schema) === ['OPTIONS' => ['ContentColorActive', 'ContentColorValue', 'ColorDisplay', 'ContentColorDisplay']],
    'Prüfer: Felder der Wertanzeige fallen in einer Aufzählung auf');

// --- Teil 1: klassische Bridge. Das Gerät „Testauto“ hat vier Cover ohne Position.
/** @var list<string> $bundleDateien */
$bundleDateien = [];

function geraetAus(array $konfiguration): DeviceHarness
{
    global $bundleDateien;
    $datei = tempnam(sys_get_temp_dir(), 'ha_list_fields_');
    if ($datei === false) {
        throw new RuntimeException('Temp-Datei für das Bundle nicht angelegt');
    }
    $bundleDateien[] = $datei;
    file_put_contents($datei, json_encode($konfiguration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return neuesGeraet([
        'SourceMode' => 'bundle',
        'BundlePath' => $datei,
        'DeviceName' => $konfiguration[0]['device_name'],
        'DeviceID'   => $konfiguration[0]['device_id'],
    ]);
}

$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/naming_collisions_20261003.json'), true, 512, JSON_THROW_ON_ERROR);
$auto = geraetAus($fixture['geraete']['Home Assistant Gerät']);
$variablen = darstellungenDer($auto->id());
foreach (['cover_fenster', 'cover_ladeanschluss_klappe', 'cover_front_kofferraum', 'cover_kofferraum'] as $ident) {
    $darstellung = $variablen[$ident]['darstellung'] ?? [];
    pruefe(($darstellung['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_ENUMERATION, "Testauto: $ident ist eine Aufzählung", json_encode($darstellung));
    $optionen = json_decode((string)($darstellung['OPTIONS'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
    pruefe(array_column($optionen, 'Value') === ['open', 'closed', 'opening', 'closing'], "Testauto: $ident bietet die vier Zustände", json_encode($optionen));
    pruefe(fremdeListenfelder($darstellung, VARIABLETYPE_STRING, $schema) === [], "Testauto: $ident trägt nur Felder der Aufzählung",
        json_encode(fremdeListenfelder($darstellung, VARIABLETYPE_STRING, $schema)));
}

$mitListe = 0;
foreach ($fixture['geraete'] as $name => $konfiguration) {
    $geraet = $name === 'Home Assistant Gerät' ? $auto : geraetAus($konfiguration);
    $mitListe += pruefeInstanz('Bridge „' . $konfiguration[0]['device_name'] . '“', $geraet->id(), $schema);
}
pruefe($mitListe >= 40, 'Bridge: Variablen mit Listen in der Darstellung geprüft', (string)$mitListe);

foreach ($bundleDateien as $datei) {
    @unlink($datei);
}

// --- Teil 2: MQTT Discovery. Jedes Gerät aus den Discovery-Bundles.
$splitter = neueFensterInstanz(DiscoverySplitterHarness::class);
DiscoveryDeviceHarness::$parentAktiv = true;
$parser = new HAMqttDiscoveryParser('homeassistant');
$mitListe = 0;
$geraete = 0;
foreach (['discovery_awtrix_20260513', 'discovery_cover_set_position_20260514', 'discovery_ems_esp_20261116',
    'discovery_mitsubishi2mqtt_20261022', 'discovery_zwavejs_20261125', 'discovery_availability_20261003'] as $bundleName) {
    $bundle = json_decode((string)file_get_contents(__DIR__ . '/fixtures/' . $bundleName . '.json'), true, 512, JSON_THROW_ON_ERROR);
    DiscoveryDeviceHarness::$splitterAntwort = [
        'Items'            => $bundle['discovery_configs'],
        'Count'            => count($bundle['discovery_configs']),
        'DiscoveryPrefix'  => 'homeassistant',
        'SessionStartedAt' => time() - 3600,
    ];
    DiscoveryDeviceHarness::$topicPayloadAntwort = ['Items' => $bundle['topic_payloads'] ?? $bundle['payloads'] ?? []];
    $deviceIds = [];
    foreach ($bundle['discovery_configs'] as $record) {
        $deviceId = $parser->resolveRecordDeviceId((string)($record['payload'] ?? $record['Payload'] ?? ''));
        if ($deviceId !== null) {
            $deviceIds[$deviceId] = true;
        }
    }
    foreach (array_keys($deviceIds) as $deviceId) {
        $g = neueFensterInstanz(DiscoveryDeviceHarness::class);
        IPS_ConnectInstance($g->id(), $splitter->id());
        $g->SetProperty('DeviceID', (string)$deviceId);
        neueAusfuehrung($g)->ApplyChanges();
        $geraete++;
        $mitListe += pruefeInstanz("Discovery $bundleName „{$deviceId}“", $g->id(), $schema);
    }
}
pruefe($geraete >= 6, 'Discovery: Geräte aus den Bundles angelegt', (string)$geraete);
pruefe($mitListe >= 10, 'Discovery: Variablen mit Listen in der Darstellung geprüft', (string)$mitListe);

ergebnis();
