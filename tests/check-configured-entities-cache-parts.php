<?php

declare(strict_types=1);

/**
 * Prüft am ECHTEN klassischen Home Assistant Device über den Kernel-Stub den Konfigurations-Cache, wenn er auf
 * mehrere Buffer verteilt ist (HAKeyedBuffer, seit build 267).
 *
 * Anlass: Code-Review 29.11.2026, Befund 2. Der Mehrteile-Weg war nur am MQTT Discovery Device geprüft
 * (check-buffer-limits.php). Das klassische Gerät liest den Cache über eigene Aufrufer: die ganze Liste über
 * HAKeyedBuffer::rows() (decodeConfiguredEntitiesBlob) und eine Zeile über HAKeyedBuffer::row()
 * (readConfiguredEntityRowFromCache), bei doppelter entity_id gewinnt das letzte Vorkommen.
 *
 * Angenommen: Ein klassisches Gerät, dessen Cache über 250.000 Bytes liegt, gibt es an keiner eigenen Anlage
 * (größtes Gerät am nuc 29.11.2026: 117 Entitäten, Zustände 67 kB). Der Supportfall 08/2026 hatte eine
 * ResolvedConfig von 150 bis 250 kB. Die Zeilen sind deshalb wie in check-configured-entities-cache.php erzeugt,
 * nur so viele, dass der Cache zwei Teile braucht.
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

const CACHE = HADeviceConstants::BUFFER_CONFIGURED_ENTITIES_CACHE;
const GERAETENAME = 'Testgerät WP';

function zeile(string $entityId, string $name): array
{
    return [
        'entity_id'           => $entityId,
        'name'                => $name,
        'domain'              => 'sensor',
        'area'                => 'Keller',
        'device_id'           => 'devid_test_wp',
        'device_name'         => GERAETENAME,
        'device_model'        => 'EHS-Modell',
        'device_manufacturer' => 'Samsung',
        'create_var'          => true,
        'attributes'          => [
            'unit_of_measurement' => '°C',
            'device_class'        => 'temperature',
            'state_class'         => 'measurement',
            'friendly_name'       => $name,
        ],
    ];
}

/** @return list<array> */
function zeilen(int $anzahl): array
{
    $rows = [];
    for ($i = 1; $i <= $anzahl; $i++) {
        $rows[] = zeile("sensor.testgeraet_wp_messwert_$i", GERAETENAME . " Messwert $i");
    }
    // Gleicher Anzeigename am Anfang und am Ende: Die Namenszähler müssen aus dem Kopf von Teil 0 kommen.
    $rows[] = zeile('sensor.testgeraet_wp_doppelname', GERAETENAME . ' Doppelname');
    array_unshift($rows, zeile('sensor.testgeraet_wp_doppelname_2', GERAETENAME . ' Doppelname'));
    // Doppelte entity_id: Die erste steht in Teil 0, die letzte in Teil 1; es gilt die letzte.
    $rows[] = zeile('sensor.testgeraet_wp_messwert_1', GERAETENAME . ' Messwert 1 zuletzt');
    return $rows;
}

/** @return array<string, int> Name => Länge der Teile des Caches (Teil 0 und folgende, solange vorhanden) */
function teile(DeviceHarness $g): array
{
    $teile = [];
    for ($i = 0; $i < 10; $i++) {
        $name = HAKeyedBuffer::partName(CACHE, $i);
        $inhalt = $g->puffer($name);
        if ($inhalt === '') {
            break;
        }
        $teile[$name] = strlen($inhalt);
    }
    return $teile;
}

function beschreibe(array $teile): string
{
    return implode(', ', array_map(static fn(string $n, int $b): string => "$n $b", array_keys($teile), $teile));
}

/** @return array<string, string> Name => Inhalt aller Teile */
function inhalte(DeviceHarness $g): array
{
    $inhalte = [];
    foreach (array_keys(teile($g)) as $name) {
        $inhalte[$name] = $g->puffer($name);
    }
    return $inhalte;
}

$bundleDatei = tempnam(sys_get_temp_dir(), 'ha_cache_teile_');
if (!pruefe($bundleDatei !== false, 'Temp-Datei für das Bundle angelegt')) {
    ergebnis();
}
register_shutdown_function(static function () use ($bundleDatei): void {
    @unlink($bundleDatei);
});
$schreibeBundle = static function (array $rows) use ($bundleDatei): void {
    file_put_contents($bundleDatei, json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
};

$rows = zeilen(500);
$schreibeBundle($rows);
$g = neuesGeraet([
    'SourceMode'           => 'bundle',
    'BundlePath'           => $bundleDatei,
    'DeviceName'           => GERAETENAME,
    'DeviceID'             => 'devid_test_wp',
    'EnableExpertDebug'    => false,
    'EnablePerformanceLog' => false,
]);
pruefe($g->status() === IS_ACTIVE, 'Setup: Instanz ist aktiv (Bundle-Modus)', (string)$g->status());

// --- Teil 1: Der Cache liegt in mehreren Teilen, jeder unter der Warngrenze, zusammen unter MAX_BYTES.
neueAusfuehrung($g)->rufe('getConfiguredEntities', 'test');
$teile = teile($g);
pruefe(count($teile) >= 2, 'Der Cache ist auf mehrere Buffer verteilt', beschreibe($teile));
pruefe(max($teile ?: [0]) < 256 * 1024, 'Jeder Teil liegt unter 256 kB', beschreibe($teile));
pruefe(array_sum($teile) <= HAKeyedBuffer::MAX_BYTES, 'Alle Teile zusammen liegen unter MAX_BYTES', (string)array_sum($teile));

// Vergleich: voller Aufbau ohne Cache in einer eigenen Ausführung.
$stand = inhalte($g);
$voll = neueAusfuehrung($g);
$voll->pufferVerwerfen();
$vollEntitaeten = $voll->rufe('getConfiguredEntities', 'test');
$vollZaehler = $voll->lies('sharedEntityBaseNameCounts');
$vollById = $voll->lies('configuredEntitiesById');
foreach ($stand as $name => $inhalt) {
    $voll->rufe('SetBuffer', $name, $inhalt);
}

// --- Teil 2: Die ganze Liste kommt aus dem Cache (rows() über alle Teile) und gleicht dem vollen Aufbau.
$f = neueAusfuehrung($g);
$ausCache = $f->rufe('getConfiguredEntities', 'test');
pruefe(inhalte($g) === $stand, 'Liste aus dem Cache: kein Neuschreiben (der Cache galt)', beschreibe(teile($g)));
pruefe($ausCache === $vollEntitaeten, 'Liste aus dem Cache gleicht dem vollen Aufbau', count($ausCache) . ' gegen ' . count($vollEntitaeten));
pruefe($f->lies('sharedEntityBaseNameCounts') === $vollZaehler, 'Namenszähler aus dem Kopf gleichen dem vollen Aufbau',
    json_encode($f->lies('sharedEntityBaseNameCounts'), JSON_UNESCAPED_UNICODE));

// --- Teil 3: Einzelne Zeilen kommen aus dem Cache (row() vom letzten Teil zum ersten).
foreach (['sensor.testgeraet_wp_messwert_2', 'sensor.testgeraet_wp_messwert_500', 'sensor.testgeraet_wp_doppelname',
    'sensor.testgeraet_wp_messwert_1'] as $entityId) {
    $f = neueAusfuehrung($g);
    $zeile = $f->rufe('getConfiguredEntityById', $entityId);
    pruefe($zeile !== null && $zeile === ($vollById[$entityId] ?? null), "Zeile $entityId aus dem Cache gleicht dem vollen Aufbau",
        json_encode($zeile['name'] ?? null, JSON_UNESCAPED_UNICODE));
    pruefe($f->lies('configuredEntitiesById') === null, "Zeile $entityId: ohne die ganze Liste zu dekodieren");
}
pruefe(($vollById['sensor.testgeraet_wp_messwert_1']['name'] ?? '') === GERAETENAME . ' Messwert 1 zuletzt',
    'Doppelte entity_id: es gilt das letzte Vorkommen (Teil 1)', (string)($vollById['sensor.testgeraet_wp_messwert_1']['name'] ?? ''));
pruefe(inhalte($g) === $stand, 'Zeilenzugriffe: kein Neuschreiben des Caches');

// --- Teil 4: Ein Teil aus einem anderen Schreibvorgang gilt nicht; die Zeile kommt dann aus dem vollen Aufbau.
$letzter = array_key_last($stand);
$fremd = preg_replace('/"_gen":"[0-9a-f]+"/', '"_gen":"00000000"', $stand[$letzter], 1);
neueAusfuehrung($g)->rufe('SetBuffer', $letzter, $fremd);
$f = neueAusfuehrung($g);
$zeile = $f->rufe('getConfiguredEntityById', 'sensor.testgeraet_wp_messwert_500');
pruefe($zeile === ($vollById['sensor.testgeraet_wp_messwert_500'] ?? null), 'Fremder Teil: die Zeile stimmt trotzdem');
pruefe(!str_contains($g->puffer($letzter), '"_gen":"00000000"'), 'Fremder Teil: durch den aktuellen Stand ersetzt');

// --- Teil 5: Wird das Gerät kleiner, bleibt kein Teil des großen Caches liegen.
$schreibeBundle(zeilen(20));
neueAusfuehrung($g)->ApplyChanges();
neueAusfuehrung($g)->rufe('getConfiguredEntities', 'test');
$klein = teile($g);
pruefe(count($klein) === 1, 'Kleines Gerät: der Cache belegt nur noch einen Buffer', beschreibe($klein));
pruefe($g->puffer(HAKeyedBuffer::partName(CACHE, 1)) === '', 'Kleines Gerät: Teil 1 des großen Caches ist leer');

ergebnis();
