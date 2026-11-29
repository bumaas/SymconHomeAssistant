<?php

declare(strict_types=1);

/**
 * Prüft am ECHTEN MQTT Discovery Device über den Kernel-Stub, dass der Verarbeitungskontext im Instanz-Buffer die
 * Grenzen des Kernels einhält, auch bei einem Gerät mit vielen Entitäten.
 *
 * Grenzen, gemessen am 29.11.2026 mit einer Testbibliothek an nuc und Testbox (beide 9.1, Rust-Edition):
 *   - über 256 kB je Buffer: Warnung „Buffer '…' ist über 256 kB“ bei jedem SetBuffer
 *   - über 512 kB je Buffer: der Kernel kürzt auf die letzten 512 kB (der Kopf fehlt dann)
 *   - über 1024 kB für alle Buffer einer Instanz zusammen: der Kernel löscht alle Buffer der Instanz
 * Die Doku zu SetBuffer nennt nur 256 kB und 1024 kB je Buffer. Der Kernel-Stub bildet Kürzung und Löschen nach,
 * die Warnung nicht; die prüft dieser Test selbst.
 *
 * Anlass: Ein Anwender mit Z-Wave JS UI (29.11.2026, Forum t/142973 #410) bekam im Log
 * „Buffer 'RuntimeContextCache' is over 256kB“. Sein größtes Gerät (Aeon Labs ZW132, 121 Entitäten) legte seinen
 * Kontext als einen Blob von 434 kB ab; 5 seiner 72 Geräte lagen über 256 kB.
 *
 * Fixture: tests/fixtures/discovery_zwavejs_gross_20261126.json (dieses Gerät, neutralisiert mit Platzhaltern
 * gleicher Länge, damit der Kontext so groß bleibt wie beim Anwender).
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

const PUFFER = 'RuntimeContextCache';
const GERAET = 'zwavejs2mqtt_0x00000001_node193';
const WARNGRENZE = 256 * 1024;
const SUMMENGRENZE = 1024 * 1024;

$bundle = json_decode((string)file_get_contents(__DIR__ . '/fixtures/discovery_zwavejs_gross_20261126.json'), true, 512, JSON_THROW_ON_ERROR);
$text = static fn(mixed $p): string => is_string($p) ? $p : json_encode($p, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$meldungen = array_map(static fn(array $s): array => [$s['topic'], $text($s['payload'])], $bundle['topic_payloads']);

DiscoveryDeviceHarness::$parentAktiv = true;
DiscoveryDeviceHarness::$topicPayloadAntwort = ['Items' => []];
$splitter = neueFensterInstanz(DiscoverySplitterHarness::class);

function antwort(array $ankuendigungen): array
{
    return ['Items' => $ankuendigungen, 'Count' => count($ankuendigungen), 'DiscoveryPrefix' => 'homeassistant', 'SessionStartedAt' => time() - 3600];
}

function geraet(array $ankuendigungen): DiscoveryDeviceHarness
{
    global $splitter;
    DiscoveryDeviceHarness::$splitterAntwort = antwort($ankuendigungen);
    $g = neueFensterInstanz(DiscoveryDeviceHarness::class);
    IPS_ConnectInstance($g->id(), $splitter->id());
    $g->SetProperty('DeviceID', GERAET);
    neueAusfuehrung($g)->ApplyChanges();
    return $g;
}

function melde(DiscoveryDeviceHarness $g, string $topic, string $payload): void
{
    neueAusfuehrung($g)->ReceiveData(mqttMeldung($topic, $payload));
}

/** @return array<string, int> Name => Länge aller Buffer der Instanz */
function puffergroessen(DiscoveryDeviceHarness $g): array
{
    $groessen = [];
    foreach ($g->rufe('GetBufferList') as $name) {
        $groessen[$name] = strlen($g->puffer($name));
    }
    arsort($groessen);
    return $groessen;
}

/** @return array<string, int> nur die Buffer des Verarbeitungskontexts */
function kontextpuffer(DiscoveryDeviceHarness $g): array
{
    return array_filter(puffergroessen($g), static fn(string $n): bool => str_starts_with($n, PUFFER), ARRAY_FILTER_USE_KEY);
}

function beschreibe(array $groessen): string
{
    return implode(', ', array_map(static fn(string $n, int $b): string => "$n $b", array_keys($groessen), $groessen));
}

/** @return array<string, mixed> Ident => Wert aller Variablen der Instanz */
function werte(DiscoveryDeviceHarness $g): array
{
    $werte = [];
    foreach (IPS_GetChildrenIDs($g->id()) as $id) {
        if (IPS_GetObject($id)['ObjectType'] === OBJECTTYPE_VARIABLE) {
            $werte[IPS_GetObject($id)['ObjectIdent']] = GetValue($id);
        }
    }
    ksort($werte);
    return $werte;
}

/** Ausschnitt für ein Topic aus dem vollen Aufbau und aus dem Cache, im selben Aufbau. */
function ausschnitt(DiscoveryDeviceHarness $g, string $topic, bool $ausCache): array
{
    $frisch = neueAusfuehrung($g);
    if ($ausCache) {
        $slice = $frisch->rufe('getTopicProcessingSlice', $topic);
        $lookup = $slice['lookup'];
        $index = $slice['topicIndex'];
    } else {
        $lookup = $frisch->rufe('buildEntityLookup', $frisch->rufe('getConfiguredEntities'));
        $index = $frisch->rufe('readTopicProcessingIndex');
    }
    $ausschnitt = ['lookup' => [], 'index' => []];
    foreach (['warnings', 'state', 'attributes', 'availability', 'climate', 'light'] as $art) {
        $keys = $index[$art][$topic] ?? [];
        if ($keys === []) {
            continue;
        }
        $ausschnitt['index'][$art] = $keys;
        foreach ($keys as $key) {
            if (isset($lookup[$key])) {
                $ausschnitt['lookup'][$key] = $lookup[$key];
            }
        }
    }
    ksort($ausschnitt['lookup']);
    return $ausschnitt;
}

// --- Teil 1: Das große Gerät hält jeden Buffer unter 256 kB und alle zusammen unter 1024 kB.
$g = geraet($bundle['discovery_configs']);
pruefe(count($bundle['discovery_configs']) === 121, 'Fixture: 121 Ankündigungen', (string)count($bundle['discovery_configs']));
[$topic, $payload] = $meldungen[0];
melde($g, $topic, $payload);
$kontext = kontextpuffer($g);
$alle = puffergroessen($g);
pruefe(array_sum($kontext) > 300000, 'Der Kontext des großen Geräts liegt im Buffer (über 300 kB, wie beim Anwender)', beschreibe($kontext));
pruefe(max($alle ?: [0]) < WARNGRENZE, 'Kein Buffer der Instanz ist über 256 kB (sonst warnt der Kernel bei jedem Schreiben)', beschreibe($alle));
pruefe(array_sum($alle) + strlen(implode('', array_keys($alle))) < SUMMENGRENZE, 'Alle Buffer der Instanz zusammen bleiben unter 1024 kB', (string)array_sum($alle));

// Die nächste Meldung kommt aus dem Cache: Die Definition wird nur für die Signatur gelesen.
DiscoveryDeviceHarness::$attributZugriffe = [];
melde($g, $meldungen[1][0], $meldungen[1][1]);
$definition = DiscoveryDeviceHarness::$attributZugriffe['r:ResolvedDeviceDefinition'] ?? 0;
pruefe($definition === 1, 'Meldung aus dem Cache: Definition einmal gelesen (kein Neuaufbau)', (string)$definition);
pruefe(kontextpuffer($g) === $kontext, 'Meldung aus dem Cache: der Kontext wird nicht neu geschrieben', beschreibe(kontextpuffer($g)));

// --- Teil 2: Der Ausschnitt aus dem Cache gleicht dem vollen Aufbau für jedes Topic des Geräts.
$index = neueAusfuehrung($g)->rufe('readTopicProcessingIndex');
$topics = [];
foreach (['warnings', 'state', 'attributes', 'availability', 'climate', 'light'] as $art) {
    $topics += array_fill_keys(array_map('strval', array_keys($index[$art])), true);
}
$abweichungen = [];
foreach (array_keys($topics) as $t) {
    if (ausschnitt($g, (string)$t, true) !== ausschnitt($g, (string)$t, false)) {
        $abweichungen[] = $t;
    }
}
pruefe(count($topics) > 100, 'Fixture: über 100 Topics im Index', (string)count($topics));
pruefe($abweichungen === [], 'Ausschnitt aus dem Cache gleicht dem vollen Aufbau (alle Topics)',
    count($abweichungen) . ' Abweichungen, z. B. ' . implode(' | ', array_slice($abweichungen, 0, 3)));

// --- Teil 3: Alle echten Meldungen ergeben mit und ohne Cache dieselben Werte.
$mitCache = geraet($bundle['discovery_configs']);
$ohneCache = geraet($bundle['discovery_configs']);
foreach ($meldungen as [$t, $p]) {
    melde($mitCache, $t, $p);
    $ohneCache->pufferVerwerfen(); // wie nach einem Kernel-Neustart: jede Meldung baut neu auf
    melde($ohneCache, $t, $p);
}
$a = werte($mitCache);
$b = werte($ohneCache);
$belegt = count(array_filter($a, static fn(mixed $w): bool => $w !== 0 && $w !== 0.0 && $w !== '' && $w !== false));
// Z-Wave JS kündigt die meisten Entitäten mit enabled_by_default false an, deshalb entstehen nur rund 20 Variablen.
pruefe($a === $b && $belegt > 5, count($meldungen) . ' Meldungen ergeben mit und ohne Cache dieselben Werte', count($a) . ' Variablen, ' . $belegt . ' belegt');

// --- Teil 4: Wird das Gerät kleiner, bleibt kein Rest des großen Kontexts liegen.
$g = geraet($bundle['discovery_configs']);
melde($g, $topic, $payload);
DiscoveryDeviceHarness::$splitterAntwort = antwort(array_slice($bundle['discovery_configs'], 0, 10));
neueAusfuehrung($g)->ApplyChanges();
pruefe(kontextpuffer($g) === [], 'Nach dem Übernehmen ist der alte Kontext ganz verworfen', beschreibe(kontextpuffer($g)));
melde($g, $topic, $payload);
$klein = kontextpuffer($g);
pruefe(count($klein) === 1 && array_sum($klein) < 50000, 'Der kleine Kontext belegt nur einen Buffer', beschreibe($klein));

// --- Teil 5: Ein beschädigter Teil des Kontexts führt zum vollen Aufbau, nicht zu falschen Werten.
$g = geraet($bundle['discovery_configs']);
melde($g, $topic, $payload);
foreach (array_keys(kontextpuffer($g)) as $name) {
    $kaputt = preg_replace('/^("e:[^\t]*")\t.*$/m', "\$1\tkein json", $g->puffer($name)) ?? '';
    $g->rufe('SetBuffer', $name, $kaputt);
}
$wertTopic = null;
foreach ($meldungen as [$t, $p]) {
    if (str_ends_with($t, '/switch_binary/endpoint_1/currentValue')) {
        $wertTopic = [$t, $p];
    }
}
pruefe($wertTopic !== null, 'Fixture: Schaltzustand von Kanal 1', '');
$vergleich = geraet($bundle['discovery_configs']);
melde($vergleich, $wertTopic[0], $wertTopic[1]);
melde($g, $wertTopic[0], $wertTopic[1]);
pruefe(werte($g) === werte($vergleich), 'Beschädigter Kontext: Die Meldung wird über den vollen Aufbau richtig verarbeitet', json_encode(array_diff_assoc(array_map('json_encode', werte($vergleich)), array_map('json_encode', werte($g)))));
$neu = kontextpuffer($g);
pruefe(max($neu ?: [0]) < WARNGRENZE && array_sum($neu) > 300000, 'Beschädigter Kontext: durch den aktuellen Stand ersetzt', beschreibe($neu));

// Ein Teil aus einem anderen Schreibvorgang (ein zweiter Schreiber kam dazwischen) gilt nicht.
$g = geraet($bundle['discovery_configs']);
melde($g, $topic, $payload);
$teile = array_keys(kontextpuffer($g));
pruefe(count($teile) >= 2, 'Der große Kontext ist auf mehrere Buffer verteilt', beschreibe(kontextpuffer($g)));
$letzter = end($teile);
$fremd = preg_replace('/^\{"_gen":"[0-9a-f]+"/', '{"_gen":"00000000"', $g->puffer($letzter), 1) ?? '';
$fremd = preg_replace('/^("e:[^\t]*")\t.*$/m', "\$1\t{\"falsch\":true}", $fremd) ?? '';
$g->rufe('SetBuffer', $letzter, $fremd);
melde($g, $wertTopic[0], $wertTopic[1]);
pruefe(werte($g) === werte($vergleich), 'Teil eines anderen Schreibvorgangs: Die Meldung wird richtig verarbeitet', json_encode(array_diff_assoc(array_map('json_encode', werte($vergleich)), array_map('json_encode', werte($g)))));
pruefe(!str_contains($g->puffer($letzter), '"_gen":"00000000"'), 'Teil eines anderen Schreibvorgangs: durch den aktuellen Stand ersetzt', substr($g->puffer($letzter), 0, 60));

// --- Teil 6: Was zu groß für die Instanz ist, wird gar nicht erst abgelegt. Sonst löschte der Kernel über 1024 kB
// alle Buffer der Instanz, auch die anderer Aufgaben. Gemeinsamer Weg beider Familien (writeKeyedBuffer).
// Die Zeilen sind die echten Entitäten des Geräts, zweimal unter verschiedenen Schlüsseln.
$g = geraet($bundle['discovery_configs']);
melde($g, $topic, $payload);
$vorher = puffergroessen($g);
$f = neueAusfuehrung($g);
$lookup = $f->rufe('getRuntimeProcessingContext', $f->rufe('buildRuntimeContextSignature'))['lookup'];
$zeilen = [];
foreach ([1, 2] as $kopie) {
    foreach ($lookup as $key => $entity) {
        $zeilen[] = ["e:$kopie:$key", $entity];
    }
}
$hatWeg = method_exists(get_parent_class($f), 'writeKeyedBuffer');
pruefe($hatWeg, 'Gemeinsamer Weg writeKeyedBuffer vorhanden', get_parent_class($f));
if ($hatWeg) {
    $ergebnis = $f->rufe('writeKeyedBuffer', 'ProbeZuGross', ['sig' => 'x'], $zeilen);
    pruefe($ergebnis['stored'] === false && $ergebnis['bytes'] > 600000, 'Zu großer Inhalt wird nicht abgelegt', json_encode($ergebnis));
    $nachher = array_filter(puffergroessen($g), static fn(string $n): bool => !str_starts_with($n, 'ProbeZuGross'), ARRAY_FILTER_USE_KEY);
    pruefe($nachher === $vorher, 'Die übrigen Buffer der Instanz bleiben unverändert', beschreibe($nachher));
    $probe = array_filter(puffergroessen($g), static fn(string $n): bool => str_starts_with($n, 'ProbeZuGross'), ARRAY_FILTER_USE_KEY);
    pruefe(array_sum($probe) < 20000, 'Vom zu großen Inhalt bleibt höchstens ein kleiner Merker', beschreibe($probe));
}

// --- Teil 7: Ein Gerät über der Grenze kodiert seinen Kontext nur einmal je Stand, nicht bei jeder Meldung.
// Review 27.11.2026, Befund 2: Bis build 267 baute jede Meldung den ganzen Blob, um ihn gleich zu verwerfen, und
// suchte dann über GetBufferList nach Resten. Fixture: ha_mqtt_discovery_bundle_ebusd.json (eigene Anlage, 10.05.2026),
// Gerät ebusd__700 mit 476 Entitäten, Kontext rund 1,1 MB.
$ebusd = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ha_mqtt_discovery_bundle_ebusd.json'), true, 512, JSON_THROW_ON_ERROR);
$ebusdMeldungen = [];
foreach ($ebusd['topic_payloads'] as $satz) {
    if (str_starts_with($satz['topic'], 'ebusd/700/')) {
        $ebusdMeldungen[] = [$satz['topic'], $text($satz['payload'])];
    }
}
DiscoveryDeviceHarness::$splitterAntwort = antwort($ebusd['discovery_configs']);
$g = neueFensterInstanz(DiscoveryDeviceHarness::class);
IPS_ConnectInstance($g->id(), $splitter->id());
$g->SetProperty('DeviceID', 'ebusd__700');
neueAusfuehrung($g)->ApplyChanges();
$f = neueAusfuehrung($g);
$anzahl = count($f->rufe('getConfiguredEntities'));
pruefe($anzahl > 400 && count($ebusdMeldungen) >= 2, 'Fixture: ebusd__700 mit über 400 Entitäten und Meldungen', "$anzahl Entitäten, " . count($ebusdMeldungen) . ' Meldungen');

melde($g, $ebusdMeldungen[0][0], $ebusdMeldungen[0][1]);
$alle = puffergroessen($g);
pruefe(max($alle ?: [0]) < WARNGRENZE && array_sum($alle) < SUMMENGRENZE, 'Gerät über der Grenze: alle Buffer bleiben klein', beschreibe($alle));
$merker = $g->puffer(PUFFER);
$kopf = HAKeyedBlob::header($merker);
pruefe(is_array($kopf) && isset($kopf['sig']) && strlen($merker) < 20000, 'Gerät über der Grenze: im Buffer liegt nur ein Merker mit dem Kopf', strlen($merker) . ' Bytes');

DiscoveryDeviceHarness::$pufferSchreibvorgaenge = [];
DiscoveryDeviceHarness::$pufferListen = 0;
melde($g, $ebusdMeldungen[1][0], $ebusdMeldungen[1][1]);
$geschrieben = array_sum(array_filter(DiscoveryDeviceHarness::$pufferSchreibvorgaenge, static fn(string $n): bool => str_starts_with($n, PUFFER), ARRAY_FILTER_USE_KEY));
pruefe($geschrieben === 0 && DiscoveryDeviceHarness::$pufferListen === 0, 'Gerät über der Grenze: die nächste Meldung schreibt den Kontext nicht und sucht keine Reste',
    "$geschrieben SetBuffer, " . DiscoveryDeviceHarness::$pufferListen . ' GetBufferList');
pruefe($g->puffer(PUFFER) === $merker, 'Gerät über der Grenze: der Merker bleibt stehen', strlen($g->puffer(PUFFER)) . ' Bytes');

// Mit und ohne Merker dieselben Werte.
$ohne = neueFensterInstanz(DiscoveryDeviceHarness::class);
IPS_ConnectInstance($ohne->id(), $splitter->id());
$ohne->SetProperty('DeviceID', 'ebusd__700');
neueAusfuehrung($ohne)->ApplyChanges();
foreach ($ebusdMeldungen as [$t, $p]) {
    melde($g, $t, $p);
    $ohne->pufferVerwerfen();
    melde($ohne, $t, $p);
}
$belegt = count(array_filter(werte($g), static fn(mixed $w): bool => $w !== 0 && $w !== 0.0 && $w !== '' && $w !== false));
pruefe(werte($g) === werte($ohne) && $belegt > 5, count($ebusdMeldungen) . ' Meldungen ergeben mit und ohne Merker dieselben Werte', count(werte($g)) . ' Variablen, ' . $belegt . ' belegt');

// Nach dem Übernehmen gilt der Merker nicht mehr, die erste Meldung prüft neu.
neueAusfuehrung($g)->ApplyChanges();
pruefe(kontextpuffer($g) === [], 'Nach dem Übernehmen ist auch der Merker verworfen', beschreibe(kontextpuffer($g)));

DiscoveryDeviceHarness::$splitterAntwort = null;
DiscoveryDeviceHarness::$topicPayloadAntwort = null;
DiscoveryDeviceHarness::$parentAktiv = false;
ergebnis();
