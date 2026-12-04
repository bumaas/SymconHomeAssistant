<?php

declare(strict_types=1);

/**
 * Prüft an den ECHTEN Modulen über den Kernel-Stub, dass ein bewusst stillgelegter Parent (Status 104) als 104
 * durch die Kette gereicht wird, ein Parent im Fehler dagegen weiter als Fehler erscheint.
 *
 * Anlass: ein Anwender, Forum t/142973 #418 (03.12.2026). Seine Home-Assistant-Maschine ist abgeschaltet, Modul
 * und Instanzen sollen für später bleiben, aber nicht rot als fehlerhaft dastehen.
 *
 * Maßstab sind die Status, die der Kern selbst meldet (Testbox, 04.12.2026, Client Socket → MQTT Client →
 * Home Assistant Splitter → 3 Devices und 7 Entities):
 *   Client Socket geschlossen (Property Open aus):  Client Socket 104, MQTT Client 104
 *   Client Socket offen, am Port kein Broker:       Client Socket 200, MQTT Client 200
 * In beiden Fällen standen Splitter, Devices und Entities bis build 273 auf 201. Den MQTT Client des Kerns kennt
 * der Stub nicht; hier steht eine Attrappe, deren Status der Test auf die gemessenen Werte stellt.
 *
 * Home Assistant im laufenden Betrieb: tests/fixtures/ha_startphase_20261020.json (`vorlage_laufend`).
 * MQTT Discovery: tests/fixtures/discovery_mitsubishi2mqtt_20261022.json.
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

const STATUS_PARENT_FEHLT = 201;            // Splitter, Device, Entity, Discovery-Splitter
const STATUS_DISCOVERY_PARENT_INAKTIV = 203; // Discovery-Gerät
const MQTT_CLIENT_FEHLER = 200;             // gemessen: MQTT Client ohne Broker
const NACHPRUEFUNG = 'DeferredApplyTimer';

/** Der MQTT Client des Kerns, soweit die Splitter ihn lesen: nur die Property `Subscriptions`. */
class MqttClientAttrappe extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Subscriptions', '[]');
    }
}

function neuerMqttClient(): int
{
    $id = IPS\ObjectManager::registerObject(OBJECTTYPE_INSTANCE);
    IPS\InstanceManager::createInstance($id, [
        'ModuleID'   => HAIds::MODULE_MQTT_CLIENT,
        'ModuleName' => 'MQTT Client',
        'ModuleType' => MODULETYPE_SPLITTER,
        'Class'      => MqttClientAttrappe::class,
    ]);
    IPS_ApplyChanges($id);
    IPS\InstanceManager::setStatus($id, IS_ACTIVE);
    return $id;
}

/** Der Stub verbindet nur Module, deren module.json er kennt; den MQTT Client des Kerns führt er nicht. */
function haengeAnMqttClient(int $instanz, int $client): void
{
    $instanzen = new ReflectionProperty(IPS\InstanceManager::class, 'instances');
    $alle = $instanzen->getValue();
    $alle[$instanz]['ConnectionID'] = $client;
    $instanzen->setValue(null, $alle);
}

function stelleStatus(int $instanz, int $status): void
{
    IPS\InstanceManager::setStatus($instanz, $status);
}

/** Der Parent hat seinen Status gewechselt: Das Kind übernimmt verzögert, wie nach IM_CHANGESTATUS. */
function uebernimm(IPSModuleStrict $modul): IPSModuleStrict
{
    $neu = neueAusfuehrung($modul);
    $neu->ApplyChanges();
    return $neu;
}

// ---------------------------------------------------------------------------------------------------------------
// Teil 1: Home Assistant Splitter unter dem MQTT Client
// ---------------------------------------------------------------------------------------------------------------
$fixture = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ha_startphase_20261020.json'), true, 512, JSON_THROW_ON_ERROR);
$deviceId = $fixture['device_id'];
$zeilen = $fixture['vorlage_laufend'];
$entityId = 'event.schlafzimmer_schlafen_taster_links_taste_1';

SplitterHarness::$haAntwort = static function (string $url, mixed $daten) use ($zeilen): ?array {
    if (str_ends_with($url, '/api/config')) {
        return ['response' => json_encode(['state' => 'RUNNING', 'version' => '2026.10.2'])];
    }
    if (str_ends_with($url, '/api/template')) {
        $vorlage = (string)($daten['template'] ?? '');
        $treffer = array_values(array_filter(
            $zeilen,
            static fn(array $z): bool => str_contains($vorlage, '"' . $z['entity_id'] . '"') || str_contains($vorlage, '"' . $z['device_id'] . '"')
        ));
        return ['response' => json_encode($treffer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
    return null;
};

$client = neuerMqttClient();
$splitter = neueFensterInstanz(SplitterHarness::class);
$splitter->SetProperty('HAUrl', 'http://127.0.0.1:9');
$splitter->SetProperty('HAToken', 'test');
$splitter->SetProperty('MQTTBaseTopic', 'homeassistant');
haengeAnMqttClient($splitter->id(), $client);
$splitter = uebernimm($splitter);
pruefe($splitter->status() === IS_ACTIVE, 'Splitter: MQTT Client aktiv → 102', 'Status ' . $splitter->status());

// Kinder im laufenden Betrieb
$geraet = neuesGeraet(['DeviceID' => $deviceId], []);
IPS_ConnectInstance($geraet->id(), $splitter->id());
$geraet = uebernimm($geraet);
$entitaet = neueEntitaet(['EntityID' => $entityId], []);
IPS_ConnectInstance($entitaet->id(), $splitter->id());
$entitaet = uebernimm($entitaet);
pruefe($geraet->status() === IS_ACTIVE, 'Device: im laufenden Betrieb 102', 'Status ' . $geraet->status());
pruefe($entitaet->status() === IS_ACTIVE, 'Entity: im laufenden Betrieb 102', 'Status ' . $entitaet->status());
$konfiguriert = [
    'Device' => $geraet->attribut('ResolvedConfig'),
    'Entity' => $entitaet->attribut('ResolvedConfig'),
];
pruefe(count(json_decode($konfiguriert['Device'], true)) === count($zeilen), 'Device: Entitäten konfiguriert');

// Client Socket geschlossen: MQTT Client 104.
stelleStatus($client, IS_INACTIVE);
SplitterHarness::$restAufrufe = [];
$splitter = uebernimm($splitter);
pruefe($splitter->status() === IS_INACTIVE, 'Splitter: MQTT Client stillgelegt (104) → 104', 'Status ' . $splitter->status());
pruefe(SplitterHarness::$restAufrufe === [], 'Splitter: stillgelegt geht kein REST-Aufruf an Home Assistant', json_encode(SplitterHarness::$restAufrufe));

// ---------------------------------------------------------------------------------------------------------------
// Teil 2: Device und Entity unter dem stillgelegten Splitter
// ---------------------------------------------------------------------------------------------------------------
$kinder = ['Device' => $geraet, 'Entity' => $entitaet];
foreach ($kinder as $art => $kind) {
    $kind = $kinder[$art] = uebernimm($kind);
    pruefe($kind->status() === IS_INACTIVE, "$art: Splitter stillgelegt (104) → 104", 'Status ' . $kind->status());
    pruefe($kind->timer(NACHPRUEFUNG) === 0, "$art: stillgelegt ist keine Nachprüfung geplant", (string)$kind->timer(NACHPRUEFUNG));
    pruefe($kind->attribut('ResolvedConfig') === $konfiguriert[$art], "$art: stillgelegt bleibt die Konfiguration");
}
pruefe(SplitterHarness::$restAufrufe === [], 'Kinder: stillgelegt geht kein REST-Aufruf an Home Assistant', json_encode(SplitterHarness::$restAufrufe));

// Am Port ist kein Broker: MQTT Client 200. Das bleibt ein Fehler.
stelleStatus($client, MQTT_CLIENT_FEHLER);
$splitter = uebernimm($splitter);
pruefe($splitter->status() === STATUS_PARENT_FEHLT, 'Splitter: MQTT Client im Fehler (200) → 201', 'Status ' . $splitter->status());
foreach ($kinder as $art => $kind) {
    $kind = $kinder[$art] = uebernimm($kind);
    pruefe($kind->status() === STATUS_PARENT_FEHLT, "$art: Splitter im Fehler (201) → 201", 'Status ' . $kind->status());
}

// Ohne Parent: weiter 201.
haengeAnMqttClient($splitter->id(), 0);
$splitter = uebernimm($splitter);
pruefe($splitter->status() === STATUS_PARENT_FEHLT, 'Splitter: ohne Parent → 201', 'Status ' . $splitter->status());
haengeAnMqttClient($splitter->id(), $client);

// Client Socket wieder offen: Alles kommt zurück.
stelleStatus($client, IS_ACTIVE);
$splitter = uebernimm($splitter);
pruefe($splitter->status() === IS_ACTIVE, 'Splitter: MQTT Client wieder aktiv → 102', 'Status ' . $splitter->status());
foreach ($kinder as $art => $kind) {
    $kind = $kinder[$art] = uebernimm($kind);
    pruefe($kind->status() === IS_ACTIVE, "$art: Splitter wieder aktiv → 102", 'Status ' . $kind->status());
    pruefe($kind->attribut('ResolvedConfig') === $konfiguriert[$art], "$art: Konfiguration wie vor dem Stilllegen");
}

// ---------------------------------------------------------------------------------------------------------------
// Teil 3: MQTT Discovery Splitter unter dem MQTT Client
// ---------------------------------------------------------------------------------------------------------------
$discoveryClient = neuerMqttClient();
$discoverySplitter = neueFensterInstanz(DiscoverySplitterHarness::class);
haengeAnMqttClient($discoverySplitter->id(), $discoveryClient);
$discoverySplitter = uebernimm($discoverySplitter);
pruefe($discoverySplitter->status() === IS_ACTIVE, 'Discovery-Splitter: MQTT Client aktiv → 102', 'Status ' . $discoverySplitter->status());

stelleStatus($discoveryClient, IS_INACTIVE);
$discoverySplitter = uebernimm($discoverySplitter);
pruefe($discoverySplitter->status() === IS_INACTIVE, 'Discovery-Splitter: MQTT Client stillgelegt (104) → 104', 'Status ' . $discoverySplitter->status());

stelleStatus($discoveryClient, MQTT_CLIENT_FEHLER);
$discoverySplitter = uebernimm($discoverySplitter);
pruefe($discoverySplitter->status() === STATUS_PARENT_FEHLT, 'Discovery-Splitter: MQTT Client im Fehler (200) → 201', 'Status ' . $discoverySplitter->status());

// ---------------------------------------------------------------------------------------------------------------
// Teil 4: MQTT Discovery Device unter dem Discovery-Splitter
// ---------------------------------------------------------------------------------------------------------------
$bundle = json_decode((string)file_get_contents(__DIR__ . '/fixtures/discovery_mitsubishi2mqtt_20261022.json'), true, 512, JSON_THROW_ON_ERROR);
DiscoveryDeviceHarness::$splitterAntwort = [
    'Items'            => $bundle['discovery_configs'],
    'Count'            => count($bundle['discovery_configs']),
    'DiscoveryPrefix'  => 'homeassistant',
    'SessionStartedAt' => time() - 3600,
];
DiscoveryDeviceHarness::$topicPayloadAntwort = ['Items' => $bundle['topic_payloads']];
$discoveryDeviceId = null;
$parser = new HAMqttDiscoveryParser('homeassistant');
foreach ($bundle['discovery_configs'] as $record) {
    $discoveryDeviceId ??= $parser->resolveRecordDeviceId((string)($record['payload'] ?? $record['Payload'] ?? ''));
}
pruefe(is_string($discoveryDeviceId) && $discoveryDeviceId !== '', 'Fixture: Discovery-Gerät gefunden', (string)$discoveryDeviceId);

stelleStatus($discoveryClient, IS_ACTIVE);
$discoverySplitter = uebernimm($discoverySplitter);
$discoveryGeraet = neueFensterInstanz(DiscoveryDeviceHarness::class);
IPS_ConnectInstance($discoveryGeraet->id(), $discoverySplitter->id());
$discoveryGeraet->SetProperty('DeviceID', (string)$discoveryDeviceId);
$discoveryGeraet = uebernimm($discoveryGeraet);
pruefe($discoveryGeraet->status() === IS_ACTIVE, 'Discovery-Gerät: im laufenden Betrieb 102', 'Status ' . $discoveryGeraet->status());
$variablen = count(IPS_GetChildrenIDs($discoveryGeraet->id()));

stelleStatus($discoveryClient, IS_INACTIVE);
$discoverySplitter = uebernimm($discoverySplitter);
$discoveryGeraet = uebernimm($discoveryGeraet);
pruefe($discoveryGeraet->status() === IS_INACTIVE, 'Discovery-Gerät: Splitter stillgelegt (104) → 104', 'Status ' . $discoveryGeraet->status());
pruefe(count(IPS_GetChildrenIDs($discoveryGeraet->id())) === $variablen, 'Discovery-Gerät: stillgelegt bleiben die Variablen',
    count(IPS_GetChildrenIDs($discoveryGeraet->id())) . ' statt ' . $variablen);

stelleStatus($discoveryClient, MQTT_CLIENT_FEHLER);
$discoverySplitter = uebernimm($discoverySplitter);
$discoveryGeraet = uebernimm($discoveryGeraet);
pruefe($discoveryGeraet->status() === STATUS_DISCOVERY_PARENT_INAKTIV, 'Discovery-Gerät: Splitter im Fehler (201) → 203', 'Status ' . $discoveryGeraet->status());

stelleStatus($discoveryClient, IS_ACTIVE);
$discoverySplitter = uebernimm($discoverySplitter);
$discoveryGeraet = uebernimm($discoveryGeraet);
pruefe($discoveryGeraet->status() === IS_ACTIVE, 'Discovery-Gerät: Splitter wieder aktiv → 102', 'Status ' . $discoveryGeraet->status());

ergebnis();
