<?php

declare(strict_types=1);

/**
 * Prüft am ECHTEN Discovery-Splitter über den Kernel-Stub, dass der Knopf „MQTT-IO reconnecten“ einen bewusst
 * geschlossenen Client Socket geschlossen lässt.
 *
 * Anlass: Code-Review 04.12.2026, Befund 1. Seit build 274 ist der geschlossene Client Socket der Weg, die
 * Anbindung stillzulegen (README, „Wie lege ich die Anbindung vorübergehend still?“). Der Knopf setzte `Open`
 * am Client Socket erst auf false und dann immer auf true, ohne den alten Wert zu lesen: Ein Druck hob die
 * Stilllegung auf.
 *
 * Maßstab sind die Status, die der Kern selbst meldet (nuc, 04.12.2026 13:20, Client Socket → MQTT Client →
 * Home Assistant MQTT Discovery Splitter):
 *   Client Socket geschlossen (Property Open aus):  Client Socket 104, MQTT Client 104, Splitter 104
 *   Client Socket offen:                            Client Socket 102, MQTT Client 102, Splitter 102
 * Client Socket und MQTT Client des Kerns kennt der Stub nicht; hier stehen Attrappen. Die des Client Socket
 * führt `Open` und setzt ihren Status wie gemessen, den Status des MQTT Client stellt der Test.
 */

require_once __DIR__ . '/device-harness.php';

error_reporting(E_ALL);

const MODUL_CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';

/** Der Client Socket des Kerns, soweit der Knopf ihn anfasst: die Property `Open` und der Status daraus. */
class ClientSocketAttrappe extends IPSModuleStrict
{
    /** @var list<bool> Wert von `Open` bei jedem Übernehmen */
    public static array $uebernahmen = [];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Open', false);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $open = $this->ReadPropertyBoolean('Open');
        self::$uebernahmen[] = $open;
        $this->SetStatus($open ? IS_ACTIVE : IS_INACTIVE);
    }
}

/** Der MQTT Client des Kerns, soweit der Splitter ihn liest: nur die Property `Subscriptions`. */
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

function status(int $instanz): int
{
    return IPS_GetInstance($instanz)['InstanceStatus'];
}

function uebernimm(IPSModuleStrict $modul): IPSModuleStrict
{
    $neu = neueAusfuehrung($modul);
    $neu->ApplyChanges();
    return $neu;
}

// ---------------------------------------------------------------------------------------------------------------
// Ausgangslage: Die Anbindung ist stillgelegt (Client Socket geschlossen).
// ---------------------------------------------------------------------------------------------------------------
$io = neueAttrappe(ClientSocketAttrappe::class, MODUL_CLIENT_SOCKET, 'Client Socket', MODULETYPE_IO);
$client = neueAttrappe(MqttClientAttrappe::class, HAIds::MODULE_MQTT_CLIENT, 'MQTT Client', MODULETYPE_SPLITTER);
haengeAn($client, $io);
IPS\InstanceManager::setStatus($client, IS_INACTIVE);

$splitter = neueFensterInstanz(DiscoverySplitterHarness::class);
haengeAn($splitter->id(), $client);
$splitter = uebernimm($splitter);

pruefe(IPS_GetProperty($io, 'Open') === false && status($io) === IS_INACTIVE, 'Ausgangslage: Client Socket geschlossen, 104', 'Status ' . status($io));
pruefe($splitter->status() === IS_INACTIVE, 'Ausgangslage: Splitter stillgelegt, 104', 'Status ' . $splitter->status());

// ---------------------------------------------------------------------------------------------------------------
// Teil 1: Der Knopf lässt den geschlossenen Client Socket in Ruhe.
// ---------------------------------------------------------------------------------------------------------------
ClientSocketAttrappe::$uebernahmen = [];
DiscoverySplitterHarness::$meldungen = [];
neueAusfuehrung($splitter)->ReconnectMqttParent();

pruefe(IPS_GetProperty($io, 'Open') === false, 'Stillgelegt: Der Client Socket bleibt geschlossen', 'Open ' . json_encode(IPS_GetProperty($io, 'Open')));
pruefe(status($io) === IS_INACTIVE, 'Stillgelegt: Der Client Socket bleibt auf 104', 'Status ' . status($io));
pruefe(ClientSocketAttrappe::$uebernahmen === [], 'Stillgelegt: Am Client Socket wird nichts übernommen', json_encode(ClientSocketAttrappe::$uebernahmen));
$hinweise = array_values(array_filter(
    DiscoverySplitterHarness::$meldungen,
    static fn(array $m): bool => str_contains($m[0], 'Client Socket') && $m[1] === KL_MESSAGE
));
pruefe(count($hinweise) === 1, 'Stillgelegt: Das Meldungsfenster nennt den geschlossenen Client Socket', json_encode(DiscoverySplitterHarness::$meldungen, JSON_UNESCAPED_UNICODE));

// ---------------------------------------------------------------------------------------------------------------
// Teil 2: Gegenprobe. Ein offener Client Socket wird wie bisher geschlossen und wieder geöffnet.
// ---------------------------------------------------------------------------------------------------------------
IPS_SetProperty($io, 'Open', true);
IPS_ApplyChanges($io);
IPS\InstanceManager::setStatus($client, IS_ACTIVE);
$splitter = uebernimm($splitter);
pruefe($splitter->status() === IS_ACTIVE, 'Gegenprobe: Splitter im laufenden Betrieb 102', 'Status ' . $splitter->status());

ClientSocketAttrappe::$uebernahmen = [];
DiscoverySplitterHarness::$meldungen = [];
neueAusfuehrung($splitter)->ReconnectMqttParent();

pruefe(ClientSocketAttrappe::$uebernahmen === [false, true], 'Offen: Der Client Socket wird geschlossen und wieder geöffnet', json_encode(ClientSocketAttrappe::$uebernahmen));
pruefe(IPS_GetProperty($io, 'Open') === true && status($io) === IS_ACTIVE, 'Offen: Der Client Socket ist danach offen, 102', 'Status ' . status($io));
pruefe(DiscoverySplitterHarness::$meldungen === [], 'Offen: keine Meldung im Meldungsfenster', json_encode(DiscoverySplitterHarness::$meldungen, JSON_UNESCAPED_UNICODE));

ergebnis();
