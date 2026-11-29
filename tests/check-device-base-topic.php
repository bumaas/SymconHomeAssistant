<?php

declare(strict_types=1);

/**
 * Prüft am ECHTEN Home Assistant Device über den Kernel-Stub, dass das Base-Topic allein aus `MQTTBaseTopic` des
 * Splitters kommt, unabhängig von Zahl und Reihenfolge der Abos im MQTT Client darunter.
 *
 * Anlass: Ein Anwender (29.11.2026, t/142973 #412) hatte nach dem Umzug auf Mosquitto im MQTT Client ein weiteres
 * Abo vor `homeassistant/#`. Das Device nahm seit der ersten Version das erste Abo als Base-Topic
 * (`readBaseTopicFromSubscriptions`) und überschrieb damit den Wert des Splitters. Sein Empfangsfilter zeigte auf
 * den falschen Pfad, die Werte blieben stehen, während Splitter und Selbsttest gesund aussahen. Die Entity las
 * schon immer nur den Splitter.
 *
 * Das Abo-Format `[{"Topic":…,"QoS":…}]` ist das der Property `Subscriptions` des MQTT Client am nuc (29.11.2026).
 *
 * Code-Review 29.11.2026, Befund 1: Seit build 271 übernahm das Device den Wert des Splitters ungekürzt. Mit
 * `homeassistant/` im Splitter zeigte der Filter auf `homeassistant//…`, der Splitter selbst kürzt mit
 * `trim(…, '/')` und blieb grün; bis build 270 hatte das erste Abo das verdeckt. Die Entity las den Wert schon
 * immer roh. Beide kürzen jetzt wie der Splitter (Teile 5 bis 7). Die Schreibweisen mit Schrägstrich oder
 * Leerraum sind angenommen, an nuc und Testbox steht keine.
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

const MQTT_CLIENT_MODULE_ID = '{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}';

/** Der MQTT Client des Kerns, soweit das Device ihn liest: nur die Property `Subscriptions`. */
class MqttClientAttrappe extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Subscriptions', '[]');
    }
}

$temp = [];

/** Splitter mit Base-Topic über einem MQTT Client mit diesen Abos. */
function splitterUeber(string $baseTopic, array $abos): SplitterHarness
{
    $io = IPS\ObjectManager::registerObject(OBJECTTYPE_INSTANCE);
    IPS\InstanceManager::createInstance($io, [
        'ModuleID'   => MQTT_CLIENT_MODULE_ID,
        'ModuleName' => 'MQTT Client',
        'ModuleType' => MODULETYPE_SPLITTER,
        'Class'      => MqttClientAttrappe::class,
    ]);
    IPS_SetProperty($io, 'Subscriptions', json_encode($abos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    IPS_ApplyChanges($io);

    $splitter = neueFensterInstanz(SplitterHarness::class);
    $splitter->SetProperty('HAUrl', 'http://127.0.0.1:9');
    $splitter->SetProperty('HAToken', 'test');
    $splitter->SetProperty('MQTTBaseTopic', $baseTopic);
    $splitter->ApplyChanges();
    $splitter->rufe('SetStatus', IS_ACTIVE);

    // Der Stub verbindet nur Module, deren module.json er kennt; den MQTT Client des Kerns führt er nicht.
    $instanzen = new ReflectionProperty(IPS\InstanceManager::class, 'instances');
    $alle = $instanzen->getValue();
    $alle[$splitter->id()]['ConnectionID'] = $io;
    $instanzen->setValue(null, $alle);

    return $splitter;
}

/** Klassisches Gerät im Bundle-Modus mit einem Schalter, angehängt an den Splitter. */
function geraetAn(SplitterHarness $splitter): DeviceHarness
{
    global $temp;
    $datei = tempnam(sys_get_temp_dir(), 'ha_base_topic_check_');
    if ($datei === false) {
        throw new RuntimeException('Temp-Datei für das Bundle nicht angelegt');
    }
    $temp[] = $datei;
    file_put_contents($datei, json_encode([[
        'entity_id'   => 'switch.garagentor',
        'name'        => 'garagentor',
        'domain'      => 'switch',
        'device_id'   => 'garage',
        'device_name' => 'Garage',
        'create_var'  => true,
        'attributes'  => ['friendly_name' => 'Garagentor'],
    ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    $g = neuesGeraet(['SourceMode' => 'bundle', 'BundlePath' => $datei, 'DeviceName' => 'Garage', 'DeviceID' => 'garage'], []);
    IPS_ConnectInstance($g->id(), $splitter->id());
    $g = neueAusfuehrung($g);
    $g->ApplyChanges();
    return $g;
}

function trifft(string $filter, string $topic): bool
{
    $paket = json_encode(['DataID' => HAIds::DATA_SPLITTER_TO_DEVICE, 'Topic' => $topic, 'Payload' => bin2hex('on')], JSON_THROW_ON_ERROR);
    $ergebnis = @preg_match('/' . $filter . '/', $paket);
    if ($ergebnis === false) {
        throw new RuntimeException('Filter ist kein gültiges Muster: ' . substr($filter, 0, 120));
    }
    return $ergebnis === 1;
}

/** Base-Topic, Filter und set-Topic des Geräts gegen das erwartete Base-Topic. */
function pruefeBaseTopic(DeviceHarness $g, string $erwartet, string $fremd, string $fall): void
{
    pruefe($g->attribut('MQTTBaseTopic') === $erwartet, "$fall: Base-Topic ist „{$erwartet}“ vom Splitter", $g->attribut('MQTTBaseTopic'));
    $filter = $g->GetReceiveDataFilter();
    pruefe(trifft($filter, "$erwartet/switch/garagentor/state"), "$fall: Filter lässt $erwartet/switch/garagentor/state durch", substr($filter, 0, 160));
    pruefe(!trifft($filter, "$fremd/switch/garagentor/state"), "$fall: Filter sperrt $fremd/switch/garagentor/state", substr($filter, 0, 160));
    $set = $g->rufe('getSetTopicForEntity', 'switch.garagentor');
    pruefe($set === "$erwartet/switch/garagentor/set", "$fall: set-Topic unter „{$erwartet}“", (string)$set);
}

// --- Teil 1: Der Fall vom 29.11.2026. Ein fremdes Abo steht vor homeassistant/#.
$s = splitterUeber('homeassistant', [['Topic' => 'Garage/#', 'QoS' => 0], ['Topic' => 'homeassistant/#', 'QoS' => 1]]);
pruefeBaseTopic(geraetAn($s), 'homeassistant', 'Garage', 'Fremdes Abo zuerst');

// --- Teil 2: Der Workaround des Anwenders (homeassistant/# zuerst) bleibt richtig.
$s = splitterUeber('homeassistant', [['Topic' => 'homeassistant/#', 'QoS' => 1], ['Topic' => 'Garage/#', 'QoS' => 0]]);
pruefeBaseTopic(geraetAn($s), 'homeassistant', 'Garage', 'homeassistant/# zuerst');

// --- Teil 3: Das statestream-Topic weicht vom Discovery-Präfix ab, beide sind abonniert. Maßgeblich ist der Splitter.
$s = splitterUeber('statestream', [['Topic' => 'homeassistant/#', 'QoS' => 1], ['Topic' => 'statestream/#', 'QoS' => 1]]);
$g = geraetAn($s);
pruefeBaseTopic($g, 'statestream', 'homeassistant', 'Eigenes statestream-Topic');

// --- Teil 4: Stellt der Anwender das Base-Topic im Splitter um, folgt das Gerät beim nächsten Übernehmen.
$s->SetProperty('MQTTBaseTopic', 'ha2');
$s->ApplyChanges();
$g = neueAusfuehrung($g);
$g->ApplyChanges();
pruefeBaseTopic($g, 'ha2', 'statestream', 'Base-Topic im Splitter umgestellt');

// --- Teil 5: Schrägstrich oder Leerraum am Rand des Base-Topics im Splitter. Der Splitter kürzt das selbst
// (Empfangsfilter, Selbsttest); das Device muss dasselbe Base-Topic verwenden.
foreach (['homeassistant/', '/homeassistant', ' homeassistant/ '] as $roh) {
    $s = splitterUeber($roh, [['Topic' => 'homeassistant/#', 'QoS' => 1]]);
    pruefeBaseTopic(geraetAn($s), 'homeassistant', 'Garage', 'Device, Splitter „' . $roh . '“');
}

// --- Teil 6: Entity am Splitter. Antworten von HA aus dem Mitschnitt ha_startphase_20261020.json (laufender Betrieb).
$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ha_startphase_20261020.json'), true, 512, JSON_THROW_ON_ERROR);
$zeilen = $fixture['vorlage_laufend'];
SplitterHarness::$haAntwort = static function (string $url, mixed $daten) use ($zeilen): ?array {
    if (str_ends_with($url, '/api/config')) {
        return ['response' => json_encode(['state' => 'RUNNING', 'version' => '2026.10.2'])];
    }
    if (str_ends_with($url, '/api/template')) {
        $vorlage = (string)($daten['template'] ?? '');
        $treffer = array_values(array_filter($zeilen, static fn(array $z): bool => str_contains($vorlage, '"' . $z['entity_id'] . '"')));
        return ['response' => json_encode($treffer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
    return null;
};
$entityId = 'event.schlafzimmer_schlafen_taster_links_taste_1';
[$entityDomain, $entityObjekt] = explode('.', $entityId, 2);

function entitaetAn(SplitterHarness $splitter, string $entityId): EntityHarness
{
    $e = neueEntitaet(['EntityID' => $entityId], []);
    IPS_ConnectInstance($e->id(), $splitter->id());
    $e = neueAusfuehrung($e);
    $e->ApplyChanges();
    return $e;
}

foreach (['homeassistant', 'homeassistant/', ' homeassistant '] as $roh) {
    $fall = 'Entity, Splitter „' . $roh . '“';
    $e = entitaetAn(splitterUeber($roh, [['Topic' => 'homeassistant/#', 'QoS' => 1]]), $entityId);
    pruefe($e->status() === IS_ACTIVE, "$fall: aktiv", 'Status ' . $e->status());
    pruefe($e->attribut('MQTTBaseTopic') === 'homeassistant', "$fall: Base-Topic ist „homeassistant“", $e->attribut('MQTTBaseTopic'));
    pruefe(trifft($e->GetReceiveDataFilter(), "homeassistant/$entityDomain/$entityObjekt/state"), "$fall: Filter lässt das eigene Topic durch", substr($e->GetReceiveDataFilter(), 0, 160));
    $set = (string)$e->rufe('getSetTopicForEntity', $entityId);
    pruefe($set === "homeassistant/$entityDomain/$entityObjekt/set", "$fall: set-Topic unter „homeassistant“", $set);
}

// --- Teil 7: Ohne Parent bleibt das gespeicherte Base-Topic (bis build 271 lieferte die Entity dann '').
$e = neueEntitaet(['EntityID' => $entityId], ['MQTTBaseTopic' => 'homeassistant']);
pruefe($e->rufe('determineBaseTopic') === 'homeassistant', 'Entity ohne Parent: gespeichertes Base-Topic bleibt', (string)$e->rufe('determineBaseTopic'));

foreach ($temp as $datei) {
    @unlink($datei);
}

ergebnis();
