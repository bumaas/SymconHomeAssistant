<?php

declare(strict_types=1);

/**
 * Prüft an den ECHTEN Splittern über den Kernel-Stub, dass der Selbsttest eine stillgelegte Anbindung als
 * solche nennt und nicht als Fehler mit Netzwerk-Hinweis.
 *
 * Anlass: Code-Review 04.12.2026, Befund 3. Seit build 274 legt der Anwender die Anbindung über den Client
 * Socket still, die Instanzen stehen dann auf 104. Der Selbsttest kannte den Fall nicht.
 *
 * Mitschnitt am nuc (04.12.2026 13:20, Client Socket geschlossen, Client Socket 104, MQTT Client 104):
 *   Home Assistant Splitter:
 *     ✗ MQTT-Parent: nicht verbunden, inaktiv oder inkompatibel
 *        → Einen aktiven MQTT Client oder MQTT Server als Parent verbinden (Status 201/202).
 *     ✗ Broker-Socket nicht verbunden (Status 104)
 *        → Host/Port/Netzwerk und die MQTT-Anmeldedaten des MQTT Clients prüfen.
 *     Fazit: 2 Fehler, 0 Warnung(en).
 *   Home Assistant MQTT Discovery Splitter:
 *     ✗ Parent: MQTT Client vorhanden, aber inaktiv
 *        → MQTT Client aktivieren/verbinden (Status 201).
 *     ✗ Broker-Socket nicht verbunden (Status 104)
 *        → Host/Port/Netzwerk und die MQTT-Anmeldedaten des MQTT Clients prüfen.
 * Der echte Fehlerfall ist an der Testbox gemessen (04.12.2026): Client Socket offen, am Port kein Broker,
 * Client Socket 200, MQTT Client 200.
 *
 * Client Socket und MQTT Client des Kerns kennt der Stub nicht; hier stehen Attrappen, deren Status der Test auf
 * die gemessenen Werte stellt. Der Stub übersetzt nicht, geprüft wird deshalb an den englischen Schlüsseln.
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

const MODUL_CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
const STATUS_OHNE_BROKER = 200; // gemessen: Client Socket und MQTT Client ohne Broker am Port

/** Der Client Socket des Kerns: Der Selbsttest liest nur seinen Status. */
class ClientSocketAttrappe extends IPSModuleStrict
{
}

/** Der MQTT Client des Kerns, soweit die Splitter ihn lesen: nur die Property `Subscriptions`. */
class MqttClientAttrappe extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Subscriptions', '[]');
    }
}

function neueAttrappe(string $klasse, string $modulId, string $name, int $typ): int
{
    $id = IPS\ObjectManager::registerObject(OBJECTTYPE_INSTANCE);
    IPS\InstanceManager::createInstance($id, [
        'ModuleID'   => $modulId,
        'ModuleName' => $name,
        'ModuleType' => $typ,
        'Class'      => $klasse,
    ]);
    IPS_ApplyChanges($id);
    IPS\InstanceManager::setStatus($id, IS_ACTIVE);
    return $id;
}

/** Der Stub verbindet nur Module, deren module.json er kennt; die Module des Kerns führt er nicht. */
function haengeAn(int $instanz, int $parent): void
{
    $instanzen = new ReflectionProperty(IPS\InstanceManager::class, 'instances');
    $alle = $instanzen->getValue();
    $alle[$instanz]['ConnectionID'] = $parent;
    $instanzen->setValue(null, $alle);
}

/** Client Socket und MQTT Client melden denselben Status, so wie an nuc und Testbox gemessen. */
function stelleKette(int $io, int $client, int $status): void
{
    IPS\InstanceManager::setStatus($io, $status);
    IPS\InstanceManager::setStatus($client, $status);
}

function uebernimm(IPSModuleStrict $modul): IPSModuleStrict
{
    $neu = neueAusfuehrung($modul);
    $neu->ApplyChanges();
    return $neu;
}

function zaehle(string $bericht, string $zeichen): int
{
    return substr_count($bericht, $zeichen);
}

// ---------------------------------------------------------------------------------------------------------------
// Teil 1: Home Assistant Splitter
// ---------------------------------------------------------------------------------------------------------------
$io = neueAttrappe(ClientSocketAttrappe::class, MODUL_CLIENT_SOCKET, 'Client Socket', MODULETYPE_IO);
$client = neueAttrappe(MqttClientAttrappe::class, HAIds::MODULE_MQTT_CLIENT, 'MQTT Client', MODULETYPE_SPLITTER);
haengeAn($client, $io);

$splitter = neueFensterInstanz(SplitterHarness::class);
$splitter->SetProperty('HAUrl', 'http://127.0.0.1:9');
$splitter->SetProperty('HAToken', 'test');
$splitter->SetProperty('MQTTBaseTopic', 'homeassistant');
haengeAn($splitter->id(), $client);
$splitter = uebernimm($splitter);

$bericht = neueAusfuehrung($splitter)->RunSelfTest();
pruefe($splitter->status() === IS_ACTIVE, 'Splitter: im laufenden Betrieb 102', 'Status ' . $splitter->status());
pruefe(
    str_contains($bericht, 'MQTT parent: active') && str_contains($bericht, 'Broker socket connected'),
    'Splitter: Im laufenden Betrieb meldet der Selbsttest Parent und Broker-Socket als verbunden',
    $bericht
);

// Client Socket geschlossen: Die Anbindung ist stillgelegt.
stelleKette($io, $client, IS_INACTIVE);
$splitter = uebernimm($splitter);
$bericht = neueAusfuehrung($splitter)->RunSelfTest();
pruefe($splitter->status() === IS_INACTIVE, 'Splitter: stillgelegt 104', 'Status ' . $splitter->status());
pruefe(
    !str_contains($bericht, 'MQTT parent: not connected, inactive or incompatible'),
    'Splitter stillgelegt: Der Parent gilt nicht als Fehler',
    $bericht
);
pruefe(
    str_contains($bericht, 'MQTT parent: paused (status 104)'),
    'Splitter stillgelegt: Der Selbsttest nennt den Parent stillgelegt',
    $bericht
);
pruefe(
    !str_contains($bericht, 'Broker socket not connected') && !str_contains($bericht, 'Check host/port/network'),
    'Splitter stillgelegt: kein Hinweis auf Host, Port und Zugangsdaten',
    $bericht
);
pruefe(
    str_contains($bericht, 'Broker socket closed (status 104)') && str_contains($bericht, 'check box "Active"'),
    'Splitter stillgelegt: Der Selbsttest nennt den geschlossenen Client Socket und das Häkchen',
    $bericht
);
pruefe(
    !str_contains($bericht, 'No MQTT data received yet') && !str_contains($bericht, 'connection may be broken'),
    'Splitter stillgelegt: Ausbleibende MQTT-Daten sind keine Warnung',
    $bericht
);
pruefe(
    zaehle($bericht, '✗') === 0 && zaehle($bericht, '⚠') === 0,
    'Splitter stillgelegt: keine Fehler und keine Warnungen',
    $bericht
);
pruefe(
    str_contains($bericht, 'Summary: the connection is paused.'),
    'Splitter stillgelegt: Das Fazit nennt die Stilllegung',
    $bericht
);

// Am Port ist kein Broker: Das bleibt ein Fehler mit dem bisherigen Hinweis.
stelleKette($io, $client, STATUS_OHNE_BROKER);
$splitter = uebernimm($splitter);
$bericht = neueAusfuehrung($splitter)->RunSelfTest();
pruefe(
    str_contains($bericht, 'MQTT parent: not connected, inactive or incompatible')
    && str_contains($bericht, 'Broker socket not connected (status 200)')
    && str_contains($bericht, 'Check host/port/network'),
    'Splitter ohne Broker: Parent und Broker-Socket bleiben Fehler',
    $bericht
);
pruefe(
    !str_contains($bericht, 'paused') && zaehle($bericht, '✗') === 2,
    'Splitter ohne Broker: zwei Fehler, nichts von Stilllegung',
    $bericht
);

// ---------------------------------------------------------------------------------------------------------------
// Teil 2: Home Assistant MQTT Discovery Splitter
// ---------------------------------------------------------------------------------------------------------------
$discoveryIo = neueAttrappe(ClientSocketAttrappe::class, MODUL_CLIENT_SOCKET, 'Client Socket', MODULETYPE_IO);
$discoveryClient = neueAttrappe(MqttClientAttrappe::class, HAIds::MODULE_MQTT_CLIENT, 'MQTT Client', MODULETYPE_SPLITTER);
haengeAn($discoveryClient, $discoveryIo);

$discoverySplitter = neueFensterInstanz(DiscoverySplitterHarness::class);
haengeAn($discoverySplitter->id(), $discoveryClient);
$discoverySplitter = uebernimm($discoverySplitter);

$bericht = neueAusfuehrung($discoverySplitter)->RunSelfTest();
pruefe($discoverySplitter->status() === IS_ACTIVE, 'Discovery-Splitter: im laufenden Betrieb 102', 'Status ' . $discoverySplitter->status());
pruefe(
    str_contains($bericht, 'Parent: MQTT Client active') && str_contains($bericht, 'Broker socket connected'),
    'Discovery-Splitter: Im laufenden Betrieb meldet der Selbsttest Parent und Broker-Socket als verbunden',
    $bericht
);
$fehlerImBetrieb = zaehle($bericht, '✗');

stelleKette($discoveryIo, $discoveryClient, IS_INACTIVE);
$discoverySplitter = uebernimm($discoverySplitter);
$bericht = neueAusfuehrung($discoverySplitter)->RunSelfTest();
pruefe($discoverySplitter->status() === IS_INACTIVE, 'Discovery-Splitter: stillgelegt 104', 'Status ' . $discoverySplitter->status());
pruefe(
    !str_contains($bericht, 'Parent: MQTT Client present but inactive') && !str_contains($bericht, 'Activate/connect the MQTT Client'),
    'Discovery-Splitter stillgelegt: Der Parent gilt nicht als Fehler',
    $bericht
);
pruefe(
    str_contains($bericht, 'Parent: MQTT Client paused (status 104)'),
    'Discovery-Splitter stillgelegt: Der Selbsttest nennt den Parent stillgelegt',
    $bericht
);
pruefe(
    !str_contains($bericht, 'Broker socket not connected') && !str_contains($bericht, 'Check host/port/network'),
    'Discovery-Splitter stillgelegt: kein Hinweis auf Host, Port und Zugangsdaten',
    $bericht
);
pruefe(
    str_contains($bericht, 'Broker socket closed (status 104)') && str_contains($bericht, 'check box "Active"'),
    'Discovery-Splitter stillgelegt: Der Selbsttest nennt den geschlossenen Client Socket und das Häkchen',
    $bericht
);
pruefe(
    !str_contains($bericht, 'No MQTT data received yet') && !str_contains($bericht, 'connection may be broken'),
    'Discovery-Splitter stillgelegt: Ausbleibende MQTT-Daten sind keine Warnung',
    $bericht
);
pruefe(
    zaehle($bericht, '✗') === $fehlerImBetrieb,
    'Discovery-Splitter stillgelegt: Die Stilllegung bringt keinen Fehler dazu',
    zaehle($bericht, '✗') . ' statt ' . $fehlerImBetrieb . "\n" . $bericht
);

stelleKette($discoveryIo, $discoveryClient, STATUS_OHNE_BROKER);
$discoverySplitter = uebernimm($discoverySplitter);
$bericht = neueAusfuehrung($discoverySplitter)->RunSelfTest();
pruefe(
    str_contains($bericht, 'Parent: MQTT Client present but inactive')
    && str_contains($bericht, 'Broker socket not connected (status 200)')
    && str_contains($bericht, 'Check host/port/network'),
    'Discovery-Splitter ohne Broker: Parent und Broker-Socket bleiben Fehler',
    $bericht
);
pruefe(!str_contains($bericht, 'paused'), 'Discovery-Splitter ohne Broker: nichts von Stilllegung', $bericht);

ergebnis();
