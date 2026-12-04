<?php

/** @noinspection PhpUnused */

/** @noinspection AutoloadingIssuesInspection */

declare(strict_types=1);

require_once __DIR__ . '/../libs/HACommonIncludes.php';

class HomeAssistantMQTTDiscoverySplitter extends IPSModuleStrict
{
    use HAParentConnectionTrait;
    use ModuleDebugTrait;
    use HAOutputBufferTrait;
    use HABundlePathTrait;

    private const string TIMER_DIAGNOSTICS_REFRESH = 'DiagnosticsRefresh';
    private const string TIMER_DEFERRED_APPLY = 'DeferredApply';
    private const string ATTRIBUTE_DISCOVERY_CACHE = 'MqttDiscoveryConfigCache';
    private const string ATTRIBUTE_TOPIC_PAYLOAD_CACHE = 'MqttTopicPayloadCache';
    private const string ATTRIBUTE_MQTT_SESSION_STATE = 'MqttSessionState';
    private const string ATTRIBUTE_DIAGNOSTICS_DIRTY = 'DiagnosticsDirty';
    private const string ATTRIBUTE_REFERENCED_TOPIC_LOOKUP = 'MqttReferencedTopicLookup';
    private const string ATTRIBUTE_BUNDLE_STATE = 'BundleState';
    private const string EXPORT_FORMAT = 'ha_mqtt_discovery_bundle';
    private const int EXPORT_VERSION = 2;
    private const int DIAGNOSTIC_PREVIEW_LIMIT = 8;
    private const int DIAGNOSTICS_REFRESH_INTERVAL_MS = 1000;
    private const int DEFERRED_APPLY_DELAY_MS = 750;
    private const string SOURCE_MODE_MQTT = 'mqtt';
    private const string SOURCE_MODE_BUNDLE = 'bundle';
    private const string TIMER_TOPIC_STATS = 'TopicStatsTimer';

    // Opt-in Topic-Statistik: zählt eingehende Messages je Entität und gibt sie periodisch aggregiert aus
    // (statt pro Message zu loggen). Der Zustand MUSS in Buffern liegen: ReceiveData (Zählen) und der
    // Timer (DumpTopicStatistics) laufen in getrennten PHP-Ausführungen, Member-Variablen überleben das
    // nicht. Ohne Buffer wäre der Zähler beim Dump immer leer und der Fensterstart auf 0 (=> riesiges
    // "Fenster <epoch>s | total=0").
    private const string BUFFER_TOPIC_STATS_COUNTS = 'TopicStatsCounts';
    private const string BUFFER_TOPIC_STATS_START  = 'TopicStatsWindowStart';

    // Das "Last MQTT message"-Attribut ist reine Diagnose. Im MQTT-Modus sieht dieser Splitter denselben
    // Firehose (~13 Messages/Sek.), ein WriteAttributeString pro Message ist also dauerhafte Last ohne
    // Mehrwert (Sekunden-Granularität). Das Label wird ohnehin nur über scheduleDiagnosticsRefresh()
    // gedebounced aktualisiert; daher reicht es, das Attribut höchstens alle paar Sekunden zu schreiben.
    // Der Drossel-Zeitstempel MUSS im Buffer liegen (ReceiveData läuft über getrennte PHP-Ausführungen).
    private const string BUFFER_LAST_MQTT_TOUCH    = 'LastMqttTouchEpoch';
    private const int LAST_MQTT_LABEL_THROTTLE_SEC = 5;

    // Vorgemerkte Cache-Änderungen (build 246, Meldung eines Anwenders): Die Zwischenspeicher für Ankündigungen und
    // Werte sind je ein Attribut mit dem ganzen Bestand als JSON, bei 2384 Ankündigungen mehrere MB. Bis build 245
    // las und schrieb jede Meldung sie komplett, die Meldungen stauten sich über Stunden. Jetzt merkt ReceiveData
    // die Meldung nur als Zeile in einem kleinen Buffer vor (BUFFER_PENDING_CHUNK . <n>, je höchstens
    // PENDING_CHUNK_BYTES, damit auch das Anhängen nicht mit der Menge wächst). In die Attribute kommen die Zeilen
    // gebündelt: per Timer, bei PENDING_MAX_CHUNKS vollen Abschnitten und vor jedem Lesen der Zwischenspeicher.
    // Buffer brauchen keine Registrierung in Create(), das Reload-Fenster betrifft sie nicht.
    private const string BUFFER_PENDING_INDEX = 'PendingCacheUpdatesIndex';
    private const string BUFFER_PENDING_CHUNK = 'PendingCacheUpdates';
    private const int PENDING_CHUNK_BYTES = 32768;
    private const int PENDING_MAX_CHUNKS = 16;
    // Die Vormerk-Sperre deckt nur Anhängen und Entnehmen (Millisekunden). Wer sie so lange nicht bekommt, verliert
    // die Meldung für den Zwischenspeicher und meldet das (Review 26.11.2026 Befund 3; bis build 248 nach 1 s still).
    private const int PENDING_LOCK_WAIT_MS = 10000;
    // Sperre der Zwischenspeicher (Bündeln und jedes Lesen-Ändern-Schreiben), Wartezeit für Leser und Schreiber.
    private const int CACHE_LOCK_WAIT_MS = 5000;
    // Abstand des Bündelns: mindestens CACHE_FLUSH_MIN_MS, sonst das Zwanzigfache der letzten Dauer (langsame
    // Hardware soll höchstens rund 5 % ihrer Zeit damit verbringen), höchstens CACHE_FLUSH_MAX_MS.
    private const string BUFFER_CACHE_FLUSH_INTERVAL = 'CacheFlushIntervalMs';
    private const int CACHE_FLUSH_MIN_MS = 5000;
    private const int CACHE_FLUSH_MAX_MS = 60000;
    // Die Diagnose im Formular baut alle Ankündigungen und Werte neu auf. Meldungen lösen das nur aus, solange
    // das Formular vor höchstens DIAGNOSTICS_LIVE_WINDOW_SEC geöffnet wurde (bis build 245 jede Sekunde).
    private const string BUFFER_FORM_OPENED_AT = 'DiagnosticsFormOpenedAt';
    private const int DIAGNOSTICS_LIVE_WINDOW_SEC = 600;

    // Selbsttest: ab welchem Alter (Sekunden) der letzte MQTT-Empfang als "veraltet" gilt.
    private const int SELFTEST_MQTT_RECENCY_SEC = 300;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->registerParentStatusTracking();
        $this->SetReceiveDataFilter('^$');

        $this->RegisterPropertyString('MQTTDiscoveryPrefix', 'homeassistant');
        $this->RegisterPropertyString('BundlePath', '');
        $this->RegisterPropertyBoolean('BundleCurrentSessionOnly', false);
        $this->RegisterPropertyBoolean('ReplayTopicsOnApply', false);
        $this->RegisterPropertyBoolean('EnableExpertDebug', false);
        $this->RegisterPropertyBoolean('EnablePerformanceLog', false);
        $this->RegisterPropertyBoolean('EnableTopicStatistics', false);
        $this->RegisterPropertyInteger('TopicStatisticsIntervalMinutes', 15);
        $this->RegisterPropertyInteger('OutputBufferSize', 10);

        // Verzögerte Übernahme über RequestAction wie Device/Entity (HADeviceCore), nicht per
        // IPS_ApplyChanges auf die eigene Instanz (Store-Review Punkt 13, build 220).
        $this->RegisterTimer(self::TIMER_DEFERRED_APPLY, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TIMER_DEFERRED_APPLY . '", "");');
        $this->RegisterTimer(self::TIMER_DIAGNOSTICS_REFRESH, 0, 'HAMD_RefreshDiscoveryDiagnostics($_IPS["TARGET"]);');
        $this->RegisterTimer(self::TIMER_TOPIC_STATS, 0, 'HAMD_DumpTopicStatistics($_IPS["TARGET"]);');
        $this->RegisterAttributeString('LastMQTTMessage', '');
        $this->RegisterAttributeString(self::ATTRIBUTE_DISCOVERY_CACHE, '{}');
        $this->RegisterAttributeString(self::ATTRIBUTE_TOPIC_PAYLOAD_CACHE, '{}');
        $this->RegisterAttributeString(self::ATTRIBUTE_MQTT_SESSION_STATE, '{}');
        $this->RegisterAttributeBoolean(self::ATTRIBUTE_DIAGNOSTICS_DIRTY, false);
        $this->RegisterAttributeString(self::ATTRIBUTE_REFERENCED_TOPIC_LOOKUP, '{}');
        $this->RegisterAttributeString(self::ATTRIBUTE_BUNDLE_STATE, '{}');

        // Zuletzt: Merkmal „Create() durchgelaufen" für das Reload-Fenster, siehe isInstanceCreated().
        $this->RegisterPropertyString('SourceMode', self::SOURCE_MODE_MQTT);
    }

    // Reload-Fenster: Beim Neuladen der Bibliothek kann eine Meldung, ein Befehl oder ein Timer die
    // Instanz treffen, während ihr Create() noch läuft — Properties, Attribute und Timer sind dann
    // nicht registriert, jeder Zugriff warnt und liefert false (Home Assistant Splitter, nuc
    // 01.10.2026: trim(false)). Jeder Einstiegspunkt prüft deshalb zuerst hier und tut im Fenster
    // nichts; Create() und ApplyChanges folgen ohnehin. Merkmal ist SourceMode, weil Create() es als
    // Letztes registriert; jede Meldung liest es ohnehin (isBundleMode), die Prüfung kostet also
    // keinen Kernel-Aufruf. ApplyChanges verwirft das Memo vorher (der Anwender kann SourceMode im
    // Formular oder per Skript geändert haben).
    private string|false|null $sourceModeMemo = null;

    private function isInstanceCreated(): bool
    {
        $this->sourceModeMemo ??= $this->readSourceModeProperty();
        return $this->sourceModeMemo !== false;
    }

    // Naht für Tests: Der Stub deklariert ReadPropertyString als `: string` und liefert kein false.
    protected function readSourceModeProperty(): string|false
    {
        return @$this->ReadPropertyString('SourceMode');
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if (($Message === IPS_KERNELMESSAGE) && (($Data[0] ?? null) === KR_READY)) {
            $this->ApplyChanges();
            return;
        }

        // Statuswechsel des Parents werden VOR dem Runtime-Gate ausgewertet: Sie treffen
        // während des Bootlaufs ein, und genau dann darf die Meldung nicht verlorengehen
        // (Muster des HomeConnect-Moduls, das ohne Gate arbeitet). Die Entprellung fängt
        // flatternde Parents ab, die mehrfach je Sekunde denselben Status melden.
        if ($Message === IM_CHANGESTATUS) {
            if (!$this->isNewParentStatus((int) ($Data[0] ?? 0))) {
                return;
            }
            $this->SetTimerInterval(self::TIMER_DEFERRED_APPLY, self::DEFERRED_APPLY_DELAY_MS);
            return;
        }

        if (!$this->isModuleRuntimeReady() || !$this->isInstanceCreated()) {
            return;
        }

        if ($this->isBundleMode()) {
            return;
        }

        if ($Message === FM_CONNECT) {
            $this->startNewMqttSession();
        } elseif ($Message === FM_DISCONNECT) {
            $this->markMqttSessionInactive();
        }

        if ($Message === FM_CONNECT || $Message === FM_DISCONNECT) {
            $this->ApplyChanges();
        }
    }

    public function ApplyChanges(): void
    {
        $this->sourceModeMemo = null;
        if (!$this->isInstanceCreated()) {
            parent::ApplyChanges();
            return;
        }
        $startedAt = microtime(true);
        $this->logPerformanceMarker(__FUNCTION__, 'start', [
            'SourceMode' => $this->getSourceMode()
        ]);
        parent::ApplyChanges();
        $this->SetTimerInterval(self::TIMER_DEFERRED_APPLY, 0);
        $this->SetTimerInterval(self::TIMER_DIAGNOSTICS_REFRESH, 0);
        $this->SetTimerInterval(self::TIMER_TOPIC_STATS, 0);
        $this->syncParentStatusMessageRegistration();
        if (!$this->isModuleRuntimeReady()) {
            $this->debugExpert('ApplyChanges', 'Kernel noch nicht bereit. Initialisierung wird bis KR_READY verschoben.', [], true);
            return;
        }
        // Hop-by-Hop-Propagation: Erst „nicht bereit" setzen, dann prüfen. Ohne diesen Zwischen-
        // schritt bleibt der Status auf dem Startwert IS_ACTIVE stehen, wenn die Prüfung ebenfalls
        // aktiv ergibt — es gäbe also gar keinen Wechsel und die Kind-Instanzen bekämen kein
        // IM_CHANGESTATUS. Genau daran hingen sie nach jedem Neustart auf „Parent inaktiv" fest.
        $this->SetStatus(201);
        $this->SetReceiveDataFilter($this->isBundleMode() ? '^$' : '.*');

        if ($this->isBundleMode()) {
            $this->applyBundleMode();
            $this->logPerformanceSample(__FUNCTION__, $startedAt, [
                'SourceMode' => $this->getSourceMode(),
                'Path' => 'bundle'
            ], true);
            return;
        }

        if (($this->readBundleState()['mode'] ?? self::SOURCE_MODE_MQTT) === self::SOURCE_MODE_BUNDLE) {
            $this->clearDiscoveryRuntimeCaches();
            $this->writeBundleState($this->buildDefaultBundleState());
            $this->WriteAttributeString('LastMQTTMessage', '');
        }

        $this->applyTopicStatisticsConfiguration();

        $this->logPerformanceMarker(__FUNCTION__, 'before_refreshMqttSessionState');
        $this->refreshMqttSessionState();
        $this->logPerformanceMarker(__FUNCTION__, 'after_refreshMqttSessionState');
        $this->logPerformanceMarker(__FUNCTION__, 'before_pruneCaches');
        $this->pruneCaches();
        $this->logPerformanceMarker(__FUNCTION__, 'after_pruneCaches');
        $this->updateDiagnosticsLabels();

        $prefix = $this->getDiscoveryPrefix();
        if ($prefix === '') {
            $this->SetStatus(202);
            $this->logPerformanceSample(__FUNCTION__, $startedAt, [
                'SourceMode' => $this->getSourceMode(),
                'Result' => 'missing_prefix'
            ], true);
            return;
        }

        if (!$this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $this->SetStatus(201);
            $this->debugExpert('ApplyChanges', 'MQTT Parent ist nicht kompatibel.', $this->buildCurrentParentDebugContext(), true);
            $this->logPerformanceSample(__FUNCTION__, $startedAt, [
                'SourceMode' => $this->getSourceMode(),
                'Result' => 'parent_incompatible'
            ], true);
            return;
        }

        if (!$this->hasCompatibleActiveParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $this->SetStatus($this->statusForInactiveParent(201));
            $this->debugExpert('ApplyChanges', 'MQTT Parent ist nicht aktiv.', $this->buildCurrentParentDebugContext(), true);
            $this->logPerformanceSample(__FUNCTION__, $startedAt, [
                'SourceMode' => $this->getSourceMode(),
                'Result' => 'parent_inactive'
            ], true);
            return;
        }

        $this->SetStatus(IS_ACTIVE);
        $this->logPerformanceSample(__FUNCTION__, $startedAt, [
            'SourceMode' => $this->getSourceMode(),
            'DiscoveryCount' => count($this->readDiscoveryCache())
        ], true);
    }

    public function GetCompatibleParents(): string
    {
        $parents = [
            'type' => 'connect',
            'modules' => [
                ['moduleID' => HAIds::MODULE_MQTT_CLIENT]
            ]
        ];

        return json_encode($parents, JSON_THROW_ON_ERROR);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident !== self::TIMER_DEFERRED_APPLY) {
            return;
        }
        // ApplyChanges prüft die Kernel-Bereitschaft selbst; hier nur das Reload-Fenster.
        if ($this->isInstanceCreated()) {
            $this->SetTimerInterval(self::TIMER_DEFERRED_APPLY, 0);
            $this->ApplyChanges();
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        // Nur die billige, strukturelle Feldsichtbarkeit (Bundle-Modus) synchron anwenden. Die schwere
        // Diagnose (buildDiagnosticsState() dekodiert alle Discovery-Configs und klassifiziert den kompletten
        // Topic-Cache) darf NICHT im Formular-Request laufen: Bei vielen Kind-Geräten blockiert das den
        // Instanz-Wizard "Schnittstelle konfigurieren" und lässt ihn hängen. Die echten Diagnose-Labels
        // werden per Timer (scheduleDiagnosticsRefresh) unmittelbar nach dem Öffnen ins offene Formular
        // nachgeladen (updateDiagnosticsLabels via updateFormFieldSafe).
        $this->applyStaticFormState($form);
        $this->SetBuffer(self::BUFFER_FORM_OPENED_AT, (string)time());
        $this->scheduleDiagnosticsRefresh();
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function ExportDiscoveryBundle(bool $includeTopicPayloads = true, bool $includeAllCachedTopics = false, bool $currentSessionOnly = false): string
    {
        $bundle = $this->buildDiscoveryExportBundle([
            'include_topic_payloads' => $includeTopicPayloads,
            'include_all_cached_topics' => $includeAllCachedTopics,
            'current_session_only' => $currentSessionOnly
        ]);

        $json = json_encode($bundle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $this->applyOutputBufferForStringResponse($json, 'ExportDiscoveryBundle');
        return $json;
    }

    public function ExportDiscoveryBundleDataUrl(bool $includeTopicPayloads = true, bool $includeAllCachedTopics = false, bool $currentSessionOnly = false): string
    {
        $json = $this->ExportDiscoveryBundle($includeTopicPayloads, $includeAllCachedTopics, $currentSessionOnly);
        $dataUrl = 'data:text/plain;charset=utf-8;base64,' . base64_encode($json);
        $this->applyOutputBufferForStringResponse($dataUrl, 'ExportDiscoveryBundleDataUrl');
        return $dataUrl;
    }

    /** @noinspection PhpUnused */
    public function RefreshDiscoveryDiagnostics(): void
    {
        if (!$this->isInstanceCreated()) {
            return;
        }
        $this->SetTimerInterval(self::TIMER_DIAGNOSTICS_REFRESH, 0);

        // Der Timer hat zwei Aufgaben: vorgemerkte Meldungen in die Zwischenspeicher schreiben und die Diagnose
        // eines offenen Formulars nachladen. Ein eigener Timer wäre erst nach Create() da (Reload-Fenster).
        $startedAt = microtime(true);
        $applied = $this->flushPendingCacheUpdates();
        if ($applied > 0) {
            $durationMs = (int)((microtime(true) - $startedAt) * 1000);
            $this->SetBuffer(self::BUFFER_CACHE_FLUSH_INTERVAL, (string)max(self::CACHE_FLUSH_MIN_MS, min(self::CACHE_FLUSH_MAX_MS, $durationMs * 20)));
        }

        // Auch im Bundle-Modus: Bis build 218 kehrte der Refresh hier zurück, das Formular zeigte dann
        // dauerhaft die Platzhalter der form.json („Quelle: MQTT“, „Bundle: nicht aktiv“).
        $dirty = $this->ReadAttributeBoolean(self::ATTRIBUTE_DIAGNOSTICS_DIRTY);
        if ($dirty) {
            $this->WriteAttributeBoolean(self::ATTRIBUTE_DIAGNOSTICS_DIRTY, false);
        }
        if ($dirty || ($applied > 0 && $this->isDiagnosticsFormWatched())) {
            $this->updateDiagnosticsLabels();
        }
    }

    public function ReconnectMqttParent(): void
    {
        if ($this->isBundleMode()) {
            $this->debugExpert(__FUNCTION__, 'MQTT IO reconnect im Bundle-Modus ignoriert.', [
                'SourceMode' => $this->getSourceMode()
            ]);
            $this->updateDiagnosticsLabels();
            return;
        }

        if (!$this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $this->debugExpert(__FUNCTION__, 'MQTT Parent ist nicht kompatibel.', $this->buildCurrentParentDebugContext(), true);
            $this->updateDiagnosticsLabels();
            return;
        }

        $mqttClientId = $this->getCurrentParentId();
        if ($mqttClientId <= 0 || !IPS_InstanceExists($mqttClientId)) {
            $this->debugExpert(__FUNCTION__, 'MQTT Parent nicht gefunden.', ['ParentID' => $mqttClientId], true);
            $this->updateDiagnosticsLabels();
            return;
        }

        $mqttClient = IPS_GetInstance($mqttClientId);
        $ioParentId = (int)($mqttClient['ConnectionID'] ?? 0);
        if ($ioParentId <= 0 || !IPS_InstanceExists($ioParentId)) {
            $this->debugExpert(__FUNCTION__, 'MQTT Parent hat keinen gültigen IO-Parent.', [
                'MQTTParentID' => $mqttClientId,
                'IOParentID' => $ioParentId
            ], true);
            $this->updateDiagnosticsLabels();
            return;
        }

        $ioReconnect = $this->reconnectIoParent($ioParentId);
        if (($ioReconnect['reason'] ?? '') === 'io_closed') {
            // Kein Fehler und kein stiller Abbruch: Der Anwender soll sehen, warum der Knopf nichts tut.
            $this->LogMessage(
                $this->Translate('Reconnect skipped: the Client Socket of the MQTT Client is closed. Set its check box "Active" to connect.'),
                KL_MESSAGE
            );
        }
        if (!($ioReconnect['supported'] ?? false)) {
            $this->debugExpert(__FUNCTION__, 'MQTT IO-Reconnect nicht möglich.', [
                'MQTTParentID' => $mqttClientId,
                'IOParentID' => $ioParentId,
                'Reason' => (string)($ioReconnect['reason'] ?? 'unsupported')
            ], true);
            $this->updateDiagnosticsLabels();
            return;
        }

        $this->debugExpert(__FUNCTION__, 'MQTT IO reconnect ausgeführt', [
            'MQTTParentID' => $mqttClientId,
            'IOParentID' => $ioParentId,
            'CloseApplied' => $ioReconnect['close_applied'] ?? false,
            'OpenApplied' => $ioReconnect['open_applied'] ?? false,
            'IOStatusAfter' => (int)($ioReconnect['status_after'] ?? 0)
        ], !($ioReconnect['close_applied'] ?? false) || !($ioReconnect['open_applied'] ?? false));

        $this->updateDiagnosticsLabels();
    }

    /** @noinspection PhpUnused */
    public function RemoveStaleDiscoveryConfigs(): void
    {
        if ($this->isBundleMode()) {
            $this->debugExpert(__FUNCTION__, 'Entfernen veralteter Discovery-Configs im Bundle-Modus ignoriert.', [
                'SourceMode' => $this->getSourceMode()
            ], true);
            $this->updateDiagnosticsLabels();
            return;
        }

        // Lesen, Filtern und Zurückschreiben unter der Sperre der Zwischenspeicher (Review 26.11.2026 Befund 1).
        $kept = [];
        $removed = [];
        $locked = $this->runWithCacheLock(function () use (&$kept, &$removed): void {
            $sessionState = $this->readMqttSessionState();
            foreach ($this->getDiscoveryConfigRecords() as $topic => $record) {
                if (is_array($record) && $this->isRecordCurrentSession($record, $sessionState)) {
                    $kept[(string)$topic] = $record;
                    continue;
                }
                $removed[] = (string)$topic;
            }
            if ($removed !== []) {
                $this->writeDiscoveryCache($kept);
                $this->syncReferencedRuntimeTopicState($kept);
            }
        });
        if (!$locked) {
            $this->debugExpert(__FUNCTION__, 'Zwischenspeicher gerade belegt, nichts entfernt.', [], true);
            echo $this->Translate('The discovery caches are busy right now. Please try again in a moment.');
            return;
        }

        if ($removed === []) {
            $this->debugExpert(__FUNCTION__, 'Keine veralteten Discovery-Configs gefunden.', [
                'RemainingCount' => count($kept)
            ]);
            $this->updateDiagnosticsLabels();
            return;
        }

        $this->updateDiagnosticsLabels();

        $this->debugExpert(__FUNCTION__, 'Veraltete Discovery-Configs entfernt.', [
            'RemovedCount' => count($removed),
            'RemovedTopics' => array_slice($removed, 0, self::DIAGNOSTIC_PREVIEW_LIMIT),
            'RemainingCount' => count($kept)
        ], true);
    }

    /**
     * Anwender-Selbsttest für den MQTT-Discovery-Pfad: fasst die vorhandenen Diagnosesignale
     * zu einer Checkliste zusammen. Aufruf per `echo HAMD_RunSelfTest($id);`; rein lesend.
     *
     * @noinspection PhpUnused
     */
    public function RunSelfTest(): string
    {
        $lines = [];
        $errors = 0;
        $warnings = 0;
        $add = static function (string $level, string $label, string $hint = '') use (&$lines, &$errors, &$warnings): void {
            $symbol = match ($level) {
                'ok' => '✓',
                'warn' => '⚠',
                'error' => '✗',
                default => '•'
            };
            if ($level === 'error') {
                $errors++;
            } elseif ($level === 'warn') {
                $warnings++;
            }
            $lines[] = $symbol . ' ' . $label;
            if ($hint !== '') {
                $lines[] = '   → ' . $hint;
            }
        };

        $bundleMode = $this->isBundleMode();

        $this->selfTestSource($add, $bundleMode);

        if (!$bundleMode) {
            $this->selfTestParent($add);
        }

        $prefix = $this->selfTestPrefix($add);

        if (!$bundleMode && $prefix !== '') {
            $this->selfTestSubscription($add, $prefix);
        }

        $total = $this->selfTestDiscoveryCache($add);

        $this->selfTestRuntimeTopics($add, $total);

        if (!$bundleMode) {
            $this->selfTestBrokerSocket($add);
            $this->selfTestCredentials($add);
            $this->selfTestLastMessage($add);
        }

        return $this->renderSelfTestSummary($lines, $errors, $warnings);
    }

    private function selfTestSource(Closure $add, bool $bundleMode): void
    {
        // 0. Quelle
        if ($bundleMode) {
            $add('•', $this->Translate('Source: Bundle (offline analysis, no live MQTT)'));
        } else {
            $add('•', $this->Translate('Source: MQTT (live)'));
        }
    }

    private function selfTestParent(Closure $add): void
    {
        // 1. Parent ist MQTT Client & aktiv
        if ($this->hasCompatibleActiveParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $add('ok', $this->Translate('Parent: MQTT Client active'));
        } elseif ($this->isConnectionPaused([HAIds::MODULE_MQTT_CLIENT])) {
            $add('•', $this->Translate('Parent: MQTT Client paused (status 104)'));
        } elseif ($this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $add(
                'error',
                $this->Translate('Parent: MQTT Client present but inactive'),
                $this->Translate('Activate/connect the MQTT Client (status 201).')
            );
        } else {
            $add(
                'error',
                $this->Translate('Parent: no MQTT Client connected'),
                $this->Translate('Discovery requires an MQTT Client as parent (an MQTT Server alone is not enough). The client may point at the local MQTT Server, e.g. 127.0.0.1:1028.')
            );
        }
    }

    private function selfTestPrefix(Closure $add): string
    {
        // 2. Discovery-Prefix gesetzt
        $prefix = $this->getDiscoveryPrefix();
        if ($prefix !== '') {
            $add('ok', sprintf($this->Translate('Discovery prefix: %s'), $prefix));
        } else {
            $add(
                'error',
                $this->Translate('Discovery prefix is empty'),
                $this->Translate('Set MQTTDiscoveryPrefix to the literal discovery prefix, typically homeassistant (status 202).')
            );
        }

        return $prefix;
    }

    private function selfTestSubscription(Closure $add, string $prefix): void
    {
        // 3. Subscription deckt <prefix>/# ab (best effort, nur MQTT-Modus)
        $covered = $this->parentSubscriptionCoversPrefix($prefix);
        if ($covered === true) {
            $add('ok', $this->Translate('Parent subscription covers the discovery prefix'));
        } elseif ($covered === false) {
            $add(
                'warn',
                sprintf($this->Translate('Parent subscription does not seem to cover "%s/#"'), $prefix),
                sprintf(
                    // Ortsangabe bewusst mit im Text: Anwender suchen die Einstellung regelmäßig im
                    // Modul selbst (zwei Supportfälle 08/2026).
                    $this->Translate('The subscription is not set here but in the MQTT Client instance this splitter is connected to — open it via "Configure interface" and enter at least %s/# in its "Subscriptions" list.'),
                    $prefix
                )
            );
        } else {
            $add('•', $this->Translate('Subscription could not be checked (parent config not readable)'));
        }
    }

    private function selfTestDiscoveryCache(Closure $add): int
    {
        // 4. Discovery-Cache befüllt + 5. veraltete Configs
        $discoveryAnalysis = $this->analyzeDiscoveryConfigRecords();
        $total = (int)($discoveryAnalysis['total_count'] ?? 0);
        $current = (int)($discoveryAnalysis['current_count'] ?? 0);
        $stale = (int)($discoveryAnalysis['stale_count'] ?? 0);
        if ($total > 0) {
            $add('ok', sprintf($this->Translate('Discovery configs cached: %d (current %d, stale %d)'), $total, $current, $stale));
        } else {
            $add(
                'error',
                $this->Translate('No discovery configs received'),
                $this->Translate('Use "Reconnect MQTT IO" to re-receive retained configs and check the subscription. Devices appear only once they publish their discovery config.')
            );
        }
        if ($stale > 0) {
            $add(
                'warn',
                sprintf($this->Translate('%d stale discovery configs from an older session'), $stale),
                $this->Translate('Use "Remove stale discovery configs" to clean them up.')
            );
        }

        return $total;
    }

    private function selfTestRuntimeTopics(Closure $add, int $total): void
    {
        // 6. Fehlende Runtime-Topics
        $topicAnalysis = $this->analyzeReferencedRuntimeTopics();
        $missing = (int)($topicAnalysis['missing_count'] ?? 0);
        if ($total > 0) {
            if ($missing > 0) {
                $coverage = $this->analyzeSubscriptionCoverage($topicAnalysis['missing_topics'] ?? []);
                if ($coverage['state'] === 'gap') {
                    $add(
                        'warn',
                        sprintf(
                            $this->Translate('%d of %d missing runtime topics are not covered by any MQTT client subscription'),
                            count($coverage['uncovered']),
                            $missing
                        ),
                        sprintf(
                            $this->Translate('Subscriptions are set in the MQTT Client instance this splitter is connected to, not here (open it via "Configure interface"). Current: %s. Add e.g. %s there (or # to cover everything).'),
                            implode(', ', $coverage['filters']),
                            implode(', ', $coverage['suggestions'])
                        )
                    );
                } else {
                    $add(
                        'warn',
                        sprintf($this->Translate('%d referenced runtime topics have no payload yet'), $missing),
                        $this->Translate('Also subscribe to the device/service topics so values arrive, e.g. zigbee2mqtt/# for Zigbee2MQTT.')
                    );
                }
            } else {
                $add('ok', $this->Translate('All referenced runtime topics have payloads'));
            }
        }
    }

    private function selfTestBrokerSocket(Closure $add): void
    {
        // 7. Broker-Socket-Status (CONNACK/Auth darüber nicht sichtbar) + MQTT-Aktivität
        if ($this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $ioStatus = $this->parentIoInstanceStatus();
            if ($ioStatus === IS_ACTIVE) {
                $add('ok', $this->Translate('Broker socket connected'));
            } elseif ($ioStatus === IS_INACTIVE) {
                // Geschlossen ist kein Netzwerkfehler: stillgelegt oder noch nie geöffnet. Es hilft das Häkchen.
                $add(
                    '•',
                    $this->Translate('Broker socket closed (status 104)'),
                    $this->Translate('The Client Socket below the MQTT Client is closed. Set its check box "Active" to connect.')
                );
            } elseif ($ioStatus !== null) {
                $add(
                    'error',
                    sprintf($this->Translate('Broker socket not connected (status %d)'), $ioStatus),
                    $this->Translate('Check host/port/network and the MQTT credentials of the MQTT Client.')
                );
            }
        }
    }

    private function selfTestCredentials(Closure $add): void
    {
        // 7a. MQTT-Zugangsdaten des Parents (fehlende Credentials sind bei Mosquitto die häufigste Ursache).
        // Kommen bereits Daten an, funktioniert der anonyme Zugang offensichtlich -> nur Info statt Warnung.
        if ($this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $credentials = $this->parentMqttCredentials();
            if ($credentials !== null) {
                if ($credentials['UserName'] === '' && $credentials['Password'] === '') {
                    if ($this->ReadAttributeString('LastMQTTMessage') === '') {
                        $add(
                            'warn',
                            $this->Translate('MQTT client has no credentials configured'),
                            $this->Translate('If the broker requires authentication (e.g. Mosquitto in Home Assistant), enter user name and password in the MQTT Client instance. Brokers that allow anonymous access work without credentials.')
                        );
                    } else {
                        $add('•', $this->Translate('MQTT client has no credentials configured (fine, the broker accepts anonymous access)'));
                    }
                } elseif ($credentials['UserName'] !== '') {
                    $add('ok', sprintf($this->Translate('MQTT credentials set (user: %s)'), $credentials['UserName']));
                }
            }
        }
    }

    private function selfTestLastMessage(Closure $add): void
    {
        // Stillgelegt kommt nichts an, das ist dann keine Warnung.
        if ($this->isConnectionPaused([HAIds::MODULE_MQTT_CLIENT])) {
            return;
        }
        $last = $this->ReadAttributeString('LastMQTTMessage');
        if ($last === '') {
            $add(
                'warn',
                $this->Translate('No MQTT data received yet'),
                $this->Translate('Check the parent connection and the subscription.')
            );
        } else {
            $age = time() - (int)strtotime($last);
            if ($age >= 0 && $age <= self::SELFTEST_MQTT_RECENCY_SEC) {
                $add('ok', sprintf($this->Translate('MQTT data received (%ds ago)'), $age));
            } else {
                $add(
                    'warn',
                    sprintf($this->Translate('Last MQTT data at %s (%s ago) – connection may be broken'), $last, $this->formatAge($age)),
                    $this->Translate('A stale value right after Apply usually means a broken connection (wrong MQTT user/password or subscription).')
                );
            }
        }
    }

    private function renderSelfTestSummary(array $lines, int $errors, int $warnings): string
    {
        // Fazit
        $lines[] = '';
        if ($errors === 0 && $warnings === 0) {
            $lines[] = $this->isConnectionPaused([HAIds::MODULE_MQTT_CLIENT])
                ? $this->Translate('Summary: the connection is paused.')
                : $this->Translate('Summary: everything looks good.');
        } else {
            $lines[] = sprintf($this->Translate('Summary: %d error(s), %d warning(s).'), $errors, $warnings);
        }
        $lines[] = '';
        $lines[] = $this->Translate('More help: README section 7 (Troubleshooting) and MQTT Explorer (https://mqtt-explorer.com/).');

        $title = $this->Translate('Self-test: Home Assistant MQTT Discovery Splitter');
        return $title . "\n\n" . implode("\n", $lines);
    }

    /**
     * Liefert die Instanz-ID des MQTT-Client-Parents, oder null, wenn kein Parent
     * gesetzt ist oder die Instanz nicht (mehr) existiert.
     */
    private function resolveExistingParentId(): ?int
    {
        $parentId = $this->getCurrentParentId();
        if ($parentId <= 0 || !IPS_InstanceExists($parentId)) {
            return null;
        }

        return $parentId;
    }

    /**
     * Liefert den InstanceStatus des IO unter dem MQTT-Client-Parent (Splitter -> MQTT Client -> IO),
     * oder null, wenn die Kette nicht auflösbar ist. CONNACK-/Auth-Fehler sind hierüber NICHT
     * sichtbar (nur die Socket-Ebene) – ergänzend dient die Aktualität der MQTT-Daten.
     */
    private function parentIoInstanceStatus(): ?int
    {
        $mqttClientId = $this->resolveExistingParentId();
        if ($mqttClientId === null) {
            return null;
        }
        $ioId = (int)(IPS_GetInstance($mqttClientId)['ConnectionID'] ?? 0);
        if ($ioId <= 0 || !IPS_InstanceExists($ioId)) {
            return null;
        }
        return (int)(IPS_GetInstance($ioId)['InstanceStatus'] ?? 0);
    }

    /**
     * Liest UserName/Password des MQTT-Client-Parents (best effort).
     * Liefert null, wenn die Parent-Konfiguration nicht lesbar ist oder keine
     * Credential-Felder enthält (z. B. anderer Parent-Modultyp).
     *
     * @return array{UserName: string, Password: string}|null
     */
    private function parentMqttCredentials(): ?array
    {
        $parentId = $this->resolveExistingParentId();
        if ($parentId === null) {
            return null;
        }

        $config = $this->readInstanceConfiguration($parentId);
        if (!is_array($config) || !array_key_exists('UserName', $config)) {
            return null;
        }

        return [
            'UserName' => trim((string)($config['UserName'] ?? '')),
            'Password' => (string)($config['Password'] ?? '')
        ];
    }

    private function formatAge(int $seconds): string
    {
        if ($seconds < 0) {
            return (string)$seconds . 's';
        }
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . 'm';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . 'h';
        }
        return intdiv($seconds, 86400) . 'd';
    }

    /**
     * Best effort: prüft, ob eine Subscription des MQTT-Client-Parents den Discovery-Prefix abdeckt.
     * Liefert true/false bei klarer Aussage, null wenn die Parent-Konfiguration nicht lesbar ist.
     */
    private function parentSubscriptionCoversPrefix(string $prefix): ?bool
    {
        $subscriptions = $this->readParentSubscriptionFilters();
        if ($subscriptions === null || $subscriptions === []) {
            return null;
        }

        foreach ($subscriptions as $sub) {
            if (HAMqttTopicFilter::filterCoversPrefix($sub, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Abonnement-Filter des MQTT-Client-Parents; null, wenn die Konfiguration nicht lesbar ist.
     *
     * @return string[]|null
     */
    private function readParentSubscriptionFilters(): ?array
    {
        $parentId = $this->resolveExistingParentId();
        if ($parentId === null) {
            return null;
        }

        $config = $this->readInstanceConfiguration($parentId);
        if (!is_array($config) || $config === []) {
            return null;
        }

        return HAMqttTopicFilter::collectSubscriptionsFromConfig($config);
    }

    /**
     * Prüft, welche der übergebenen Topics von den Abonnements des MQTT-Client-Parents
     * abgedeckt sind. state: 'ok' = alle abgedeckt, 'gap' = mindestens eines nicht,
     * 'unknown' = Abonnements nicht lesbar, 'not_applicable' = Bundle-Modus oder
     * Parent ist kein MQTT Client.
     *
     * @param string[] $topics
     * @return array{state: string, filters: string[], uncovered: string[], suggestions: string[]}
     */
    private function analyzeSubscriptionCoverage(array $topics): array
    {
        $result = [
            'state' => 'not_applicable',
            'filters' => [],
            'uncovered' => [],
            'suggestions' => []
        ];

        if ($this->isBundleMode() || !$this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            return $result;
        }

        $filters = $this->readParentSubscriptionFilters();
        if ($filters === null || $filters === []) {
            $result['state'] = 'unknown';
            return $result;
        }

        $uncovered = HAMqttTopicFilter::uncoveredTopics($topics, $filters);
        $result['state'] = $uncovered === [] ? 'ok' : 'gap';
        $result['filters'] = $filters;
        $result['uncovered'] = $uncovered;
        $result['suggestions'] = HAMqttTopicFilter::suggestFilters($uncovered);

        return $result;
    }

    /** @noinspection PhpUnused */
    public function ReplayBundleTopicsToChildren(): void
    {
        if (!$this->isBundleMode()) {
            $this->debugExpert(__FUNCTION__, 'Replay nur im Bundle-Modus verfügbar.', [
                'SourceMode' => $this->getSourceMode()
            ], true);
            return;
        }

        $this->replayCachedTopicPayloadsToChildren();
    }

    public function ForwardData(string $JSONString): string
    {
        if (!$this->isModuleRuntimeReady() || !$this->isInstanceCreated()) {
            return '';
        }

        try {
            $data = json_decode($JSONString, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->debugExpert('ForwardData', 'Invalid JSON', ['Error' => $e->getMessage()]);
            return '';
        }

        $dataId = $data['DataID'] ?? '';
        if ($dataId === HAIds::DATA_MQTT_DISCOVERY_DEVICE_TO_SPLITTER) {
            if (array_key_exists('DiscoveryAction', $data)) {
                return $this->handleDiscoveryRequest($data);
            }

            if ($this->isBundleMode()) {
                $this->debugExpert(__FUNCTION__, 'MQTT Command im Bundle-Modus verworfen.', [
                    'Topic' => (string)($data['Topic'] ?? ''),
                    'QoS' => (int)($data['QualityOfService'] ?? 0),
                    'Retain' => (bool)($data['Retain'] ?? false)
                ], true);
                return '';
            }

            $data['DataID'] = HAIds::DATA_MQTT_TX;
            $startedAt = microtime(true);
            $result = $this->SendDataToParent(json_encode($data, JSON_THROW_ON_ERROR));
            $this->logPerformanceSample('ForwardData.SendDataToParent', $startedAt, [
                'topic' => (string)($data['Topic'] ?? '')
            ]);
            return $result;
        }

        return $this->SendDataToParent($JSONString);
    }

    public function ReceiveData(string $JSONString): string
    {
        if (!$this->isModuleRuntimeReady() || !$this->isInstanceCreated()) {
            return '';
        }

        if ($this->isBundleMode()) {
            return '';
        }

        try {
            $data = json_decode($JSONString, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->debugExpert('ReceiveData', 'Invalid JSON', ['Error' => $e->getMessage()]);
            return '';
        }

        $dataId = $data['DataID'] ?? '';
        if ($dataId === HAIds::DATA_MQTT_RX || $dataId === HAIds::DATA_MQTT_TX) {
            $topic = (string)($data['Topic'] ?? '');

            // Statistik VOR dem Bookkeeping-Drop zählen, damit die echte eingehende Last je Gerät sichtbar wird.
            if ($this->isTopicStatisticsEnabled()) {
                $this->recordTopicStatistic($topic, strlen((string)($data['Payload'] ?? '')));
            }

            // Universelle HA-Bookkeeping-Topics (Zeitstempel etc.) sind keine Discovery-Configs und keine von
            // Discovery referenzierten Runtime-Topics; sie werden ohnehin nicht gecacht und vom Device verworfen.
            // Vor dem Broadcast abzuweisen erspart die teure synchrone Weiterleitung an alle Kinder.
            if (HADomainCatalog::isIgnorableBookkeepingTopic($topic)) {
                return '';
            }

            $messageStartedAt = microtime(true);

            $stepStartedAt = microtime(true);
            $this->refreshMqttSessionState();
            $this->logPerformanceSample('ReceiveData.refreshMqttSessionState', $stepStartedAt);

            $stepStartedAt = microtime(true);
            $this->touchLastMqttMessage();
            $this->logPerformanceSample('ReceiveData.writeLastMQTTMessage', $stepStartedAt);

            $metadata = [
                'retained' => array_key_exists('Retain', $data) ? (bool)$data['Retain'] : null,
                'qos' => array_key_exists('QualityOfService', $data) ? (int)$data['QualityOfService'] : null,
                'direction' => $dataId === HAIds::DATA_MQTT_TX ? 'tx' : 'rx'
            ];

            // Nur vormerken: Die Zwischenspeicher fasst der heiße Pfad nicht an (siehe BUFFER_PENDING_CHUNK).
            $stepStartedAt = microtime(true);
            $this->queueCacheUpdate($topic, (string)($data['Payload'] ?? ''), $metadata);
            $this->logPerformanceSample('ReceiveData.queueCacheUpdate', $stepStartedAt, ['topic' => $topic]);

            $this->scheduleCacheFlush();

            $data['DataID'] = HAIds::DATA_MQTT_DISCOVERY_SPLITTER_TO_DEVICE;
            $stepStartedAt = microtime(true);
            $this->SendDataToChildren(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->logPerformanceSample('ReceiveData.SendDataToChildren', $stepStartedAt);

            $this->logPerformanceSample('ReceiveData.total', $messageStartedAt, [
                'topic' => $topic,
                'direction' => $metadata['direction']
            ]);
            return '';
        }

        $this->SendDataToChildren($JSONString);
        return '';
    }

    private function handleDiscoveryRequest(array $data): string
    {
        $action = trim((string)($data['DiscoveryAction'] ?? ''));
        if ($action === '') {
            return json_encode(['Error' => 'Missing DiscoveryAction'], JSON_THROW_ON_ERROR);
        }

        return match ($action) {
            'GetDiscoveryConfigs' => $this->encodeDiscoveryRequestResponse(
                $this->buildDiscoveryResponse(is_string($data['DeviceID'] ?? null) ? $data['DeviceID'] : null),
                'GetDiscoveryConfigs'
            ),
            'GetTopicPayloads' => $this->encodeDiscoveryRequestResponse(
                $this->buildTopicPayloadResponse($data['Topics'] ?? []),
                'GetTopicPayloads'
            ),
            'ExportDiscoveryBundle' => json_encode($this->buildDiscoveryExportBundle($data['Options'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => json_encode(['Error' => 'Unsupported DiscoveryAction'], JSON_THROW_ON_ERROR)
        };
    }

    private function encodeDiscoveryRequestResponse(array $payload, string $context): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->applyOutputBufferForStringResponse($json, $context);
        return $json;
    }

    private function updateDiagnosticsLabels(): void
    {
        $state = $this->buildDiagnosticsState();
        foreach ($state['captions'] as $field => $caption) {
            $this->updateFormFieldSafe($field, 'caption', $caption);
        }
        $hasStale = $state['has_stale'];
        // GetConfigurationForm() rendert das Formular ohne Diagnose und stößt genau einen aufgeschobenen
        // Refresh an (Dirty-Flag). Dieser erste Refresh nach dem Öffnen darf die Popups daher sichtbar setzen,
        // wenn veraltete Discovery-Configs bzw. nicht abonnierte referenzierte Topics vorliegen. Da pro Öffnen
        // nur ein Refresh läuft, springen sie nicht nach jeder Aktualisierung erneut auf.
        $this->updateFormFieldSafe('DiagDiscoveryAlert', 'visible', $hasStale);
        $this->updateFormFieldSafe('ButtonRemoveStaleDiscovery', 'visible', $hasStale && !$this->isBundleMode());
        $this->updateFormFieldSafe('DiagSubscriptionAlert', 'visible', (bool)($state['has_subscription_gap'] ?? false));
    }

    // Schreibt das LastMQTTMessage-Attribut höchstens alle LAST_MQTT_LABEL_THROTTLE_SEC Sekunden, damit die
    // Diagnose nicht pro eingehender Message persistiert (siehe BUFFER_LAST_MQTT_TOUCH). Das Label selbst wird
    // weiterhin über scheduleDiagnosticsRefresh() gedebounced aus diesem Attribut aktualisiert.
    private function touchLastMqttMessage(): void
    {
        $now = time();
        $last = (int)$this->GetBuffer(self::BUFFER_LAST_MQTT_TOUCH);
        if ($last > 0 && ($now - $last) < self::LAST_MQTT_LABEL_THROTTLE_SEC) {
            return;
        }
        $this->SetBuffer(self::BUFFER_LAST_MQTT_TOUCH, (string)$now);
        $this->WriteAttributeString('LastMQTTMessage', date('Y-m-d H:i:s', $now));
    }

    private function scheduleDiagnosticsRefresh(): void
    {
        $this->WriteAttributeBoolean(self::ATTRIBUTE_DIAGNOSTICS_DIRTY, true);
        // Immer neu stellen: Läuft der Timer schon für das Bündeln (bis zu CACHE_FLUSH_MAX_MS), wartete das
        // gerade geöffnete Formular sonst so lange auf seine Diagnose.
        $this->SetTimerInterval(self::TIMER_DIAGNOSTICS_REFRESH, self::DIAGNOSTICS_REFRESH_INTERVAL_MS);
    }

    private function isDiagnosticsFormWatched(): bool
    {
        $openedAt = (int)$this->GetBuffer(self::BUFFER_FORM_OPENED_AT);
        return $openedAt > 0 && time() - $openedAt <= self::DIAGNOSTICS_LIVE_WINDOW_SEC;
    }

    private function scheduleCacheFlush(): void
    {
        if ($this->GetTimerInterval(self::TIMER_DIAGNOSTICS_REFRESH) > 0) {
            return;
        }
        $interval = (int)$this->GetBuffer(self::BUFFER_CACHE_FLUSH_INTERVAL);
        $this->SetTimerInterval(self::TIMER_DIAGNOSTICS_REFRESH, max(self::CACHE_FLUSH_MIN_MS, min(self::CACHE_FLUSH_MAX_MS, $interval)));
    }

    private function pendingLockName(): string
    {
        return 'HAMD_PendingCacheUpdates_' . $this->InstanceID;
    }

    // Heißer Pfad: hängt die Meldung als Zeile an den laufenden Abschnitt. Empfangszeit und Sitzung werden jetzt
    // festgehalten, damit der spätere Eintrag sie trägt und nicht die Zeit des Bündelns. Der Payload bleibt hex,
    // wie er vom MQTT Client kommt (binäre Payloads überstehen so das JSON).
    private function queueCacheUpdate(string $topic, string $payloadHex, array $metadata): void
    {
        $topic = trim($topic, '/');
        if ($topic === '') {
            return;
        }

        $line = json_encode([
            $topic,
            $payloadHex,
            time(),
            $this->readMqttSessionState()['id'],
            $metadata['retained'] ?? null,
            $metadata['qos'] ?? null,
            $metadata['direction'] ?? ''
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        // ReceiveData und der Timer laufen in getrennten Threads; ohne Sperre ginge eine Zeile verloren, die
        // zwischen Lesen und Leeren des Abschnitts angehängt wird. Die Geräte bekommen die Meldung auch dann, wenn
        // sie hier verloren geht, nur der Zwischenspeicher nicht; deshalb eine Warnung statt Stille.
        if (!$this->enterSemaphore($this->pendingLockName(), self::PENDING_LOCK_WAIT_MS)) {
            $this->LogMessage(sprintf($this->Translate('Message on %s was not cached because the pending buffer stayed locked.'), $topic), KL_WARNING);
            return;
        }
        try {
            $index = max(0, (int)$this->GetBuffer(self::BUFFER_PENDING_INDEX));
            $chunk = $this->GetBuffer(self::BUFFER_PENDING_CHUNK . $index);
            if ($chunk !== '' && strlen($chunk) + strlen($line) > self::PENDING_CHUNK_BYTES) {
                $index++;
                $chunk = '';
                $this->SetBuffer(self::BUFFER_PENDING_INDEX, (string)$index);
            }
            $this->SetBuffer(self::BUFFER_PENDING_CHUNK . $index, $chunk . $line);
        } finally {
            IPS_SemaphoreLeave($this->pendingLockName());
        }

        // Voller Vormerk-Puffer: selbst bündeln, aber nur, wenn die Sperre sofort frei ist. Läuft schon ein
        // Bündeln, nimmt das nächste die Abschnitte mit (der Timer ist gestellt). Auf die Sperre zu warten, hielt
        // bis build 248 jede weitere Meldung bis zu 5 s auf (Review 26.11.2026 Befund 2).
        if ($index >= self::PENDING_MAX_CHUNKS) {
            $this->flushPendingCacheUpdates(0);
        }
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: string, 4: ?bool, 5: ?int, 6: string}> */
    private function takePendingCacheUpdates(): array
    {
        if (!$this->enterSemaphore($this->pendingLockName(), self::PENDING_LOCK_WAIT_MS)) {
            return [];
        }
        try {
            $index = max(0, (int)$this->GetBuffer(self::BUFFER_PENDING_INDEX));
            $raw = '';
            for ($i = 0; $i <= $index; $i++) {
                $chunk = $this->GetBuffer(self::BUFFER_PENDING_CHUNK . $i);
                if ($chunk !== '') {
                    $raw .= $chunk;
                    $this->SetBuffer(self::BUFFER_PENDING_CHUNK . $i, '');
                }
            }
            if ($index > 0) {
                $this->SetBuffer(self::BUFFER_PENDING_INDEX, '');
            }
        } finally {
            IPS_SemaphoreLeave($this->pendingLockName());
        }

        // Eine abgeschnittene oder fremde Zeile (Buffer werden beim Sichern gekürzt) fällt einzeln weg.
        $entries = [];
        foreach (explode("\n", $raw) as $line) {
            if ($line === '') {
                continue;
            }
            $entry = json_decode($line, true);
            if (!is_array($entry) || count($entry) < 7 || !is_string($entry[0]) || !is_string($entry[1])) {
                continue;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    private function discardPendingCacheUpdates(): void
    {
        $this->takePendingCacheUpdates();
    }

    private bool $flushingCacheUpdates = false;
    private int $cacheLockDepth = 0;

    private function cacheLockName(): string
    {
        return 'HAMD_CacheFlush_' . $this->InstanceID;
    }

    // Naht für die Tests (sie sehen so, wie lange das Modul auf eine Sperre warten würde).
    protected function enterSemaphore(string $Name, int $Milliseconds): bool
    {
        return IPS_SemaphoreEnter($Name, $Milliseconds);
    }

    /**
     * Führt $work unter der Sperre der Zwischenspeicher aus. Wer sie liest, ändert und zurückschreibt, muss das
     * hier tun: Sonst schreibt er einen Stand zurück, dem die Meldungen eines gleichzeitig laufenden Bündelns
     * fehlen (Review 26.11.2026 Befund 1). Innerhalb der Sperre läuft $work direkt. false heißt: Die Sperre wurde
     * nicht frei, $work ist nicht gelaufen.
     */
    private function runWithCacheLock(Closure $work, int $waitMs = self::CACHE_LOCK_WAIT_MS): bool
    {
        if ($this->cacheLockDepth > 0) {
            $work();
            return true;
        }
        if (!$this->enterSemaphore($this->cacheLockName(), $waitMs)) {
            return false;
        }
        $this->cacheLockDepth++;
        try {
            $work();
        } finally {
            $this->cacheLockDepth--;
            IPS_SemaphoreLeave($this->cacheLockName());
        }
        return true;
    }

    /**
     * Schreibt die vorgemerkten Meldungen in die Zwischenspeicher. Läuft vor jedem Lesen (readDiscoveryCache,
     * readTopicPayloadCache, readReferencedTopicLookup), per Timer und bei vollem Vormerk-Puffer. Bekommt ein
     * Leser die Sperre nicht, liest er den Stand ohne die Meldungen, die gerade gebündelt werden; zurückschreiben
     * darf er ihn dann nicht (runWithCacheLock).
     *
     * @return int Zahl der verarbeiteten Meldungen
     */
    private function flushPendingCacheUpdates(int $waitMs = self::CACHE_LOCK_WAIT_MS): int
    {
        if ($this->flushingCacheUpdates) {
            return 0;
        }
        // Der häufigste Fall kostet nur zwei Buffer-Lesungen.
        if ($this->GetBuffer(self::BUFFER_PENDING_INDEX) === '' && $this->GetBuffer(self::BUFFER_PENDING_CHUNK . '0') === '') {
            return 0;
        }
        // Im Bundle-Modus stammen die Zwischenspeicher aus der Datei; Reste aus dem MQTT-Betrieb gehören nicht hinein.
        if ($this->isBundleMode()) {
            $this->discardPendingCacheUpdates();
            return 0;
        }

        $count = 0;
        $this->runWithCacheLock(function () use (&$count): void {
            $this->flushingCacheUpdates = true;
            try {
                $entries = $this->takePendingCacheUpdates();
                if ($entries === []) {
                    return;
                }
                $startedAt = microtime(true);
                $this->applyPendingCacheUpdates($entries);
                $this->logPerformanceSample('flushPendingCacheUpdates', $startedAt, ['Count' => count($entries)]);
                $count = count($entries);
            } finally {
                $this->flushingCacheUpdates = false;
            }
        }, $waitMs);
        return $count;
    }

    // Verarbeitet die Meldungen in Empfangsreihenfolge mit demselben Ergebnis wie bis build 245 je Meldung, liest
    // und schreibt jedes Attribut aber höchstens einmal. Ein Wert zählt nur, wenn sein Topic zu diesem Zeitpunkt
    // von einer Ankündigung referenziert ist; eine Ankündigung aus demselben Bündel erweitert die Referenzen sofort.
    private function applyPendingCacheUpdates(array $entries): void
    {
        $prefix = $this->getDiscoveryPrefix();
        $lookup = $this->readReferencedTopicLookup();
        $discovery = null;
        $payloads = null;
        $discoveryChanged = false;
        $payloadsChanged = false;

        foreach ($entries as [$topic, $payloadHex, $receivedAt, $sessionId, $retained, $qos, $direction]) {
            $payload = $this->decodePayload($payloadHex);
            $metadata = ['retained' => $retained, 'qos' => $qos, 'direction' => $direction];

            if (!$this->isDiscoveryConfigTopic($topic, $prefix)) {
                // Nicht referenzierte Topics stehen nie im Zwischenspeicher (jede Änderung der Referenzen filtert
                // ihn), dafür muss er also nicht geladen werden.
                if (!isset($lookup[$topic])) {
                    continue;
                }
                $payloads ??= $this->readTopicPayloadCache();
                if (trim($payload) === '') {
                    if (isset($payloads[$topic])) {
                        unset($payloads[$topic]);
                        $payloadsChanged = true;
                    }
                    continue;
                }
                $record = $this->createCacheRecord($topic, $payload, $metadata, true, (int)$receivedAt, (string)$sessionId);
                if ($record !== null && !$this->isEquivalentCacheRecord($payloads[$topic] ?? null, $record)) {
                    $payloads[$topic] = $record;
                    $payloadsChanged = true;
                }
                continue;
            }

            $discovery ??= $this->readDiscoveryCache();
            $record = trim($payload) === '' ? null : $this->createCacheRecord($topic, $payload, $metadata, false, (int)$receivedAt, (string)$sessionId);
            if ($record === null) {
                if (isset($discovery[$topic])) {
                    unset($discovery[$topic]);
                    $discoveryChanged = true;
                }
                if (trim($payload) !== '') {
                    $this->debugExpert(__FUNCTION__, 'Discovery-Payload nicht cachefähig', [
                        'Topic' => $topic,
                        'PayloadBytes' => strlen($payload)
                    ], true);
                }
                continue;
            }
            if (!$this->isEquivalentCacheRecord($discovery[$topic] ?? null, $record)) {
                $discovery[$topic] = $record;
                $discoveryChanged = true;
                foreach ($this->collectReferencedTopicsFromDiscoveryConfigs([$record]) as $referenced) {
                    $referenced = trim($referenced, '/');
                    if ($referenced !== '') {
                        $lookup[$referenced] = true;
                    }
                }
            }
        }

        if ($discoveryChanged) {
            // Entfernte oder ersetzte Ankündigungen können Referenzen wegnehmen: einmal neu aufbauen und filtern.
            $this->writeJsonAttribute(self::ATTRIBUTE_DISCOVERY_CACHE, $discovery);
            $lookup = $this->buildReferencedTopicLookup($discovery);
            $this->writeReferencedTopicLookup($lookup);
            $payloads ??= $this->readTopicPayloadCache();
            $this->writeJsonAttribute(self::ATTRIBUTE_TOPIC_PAYLOAD_CACHE, $this->filterRuntimeCacheToReferencedTopics($payloads, $lookup));
        } elseif ($payloadsChanged) {
            $this->writeJsonAttribute(self::ATTRIBUTE_TOPIC_PAYLOAD_CACHE, $payloads);
        }
    }

    // Ohne den Vergleich mit dem alten Stand (writeJsonAttributeIfChanged läse das Attribut dafür noch einmal).
    private function writeJsonAttribute(string $attribute, array $value): void
    {
        $this->WriteAttributeString($attribute, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function getInstanceStatusName(int $status): string
    {
        return match ($status) {
            IS_CREATING => 'IS_CREATING',
            IS_ACTIVE => 'IS_ACTIVE',
            IS_DELETING => 'IS_DELETING',
            IS_INACTIVE => 'IS_INACTIVE',
            IS_NOTCREATED => 'IS_NOTCREATED',
            default => ''
        };
    }

    private function updateFormFieldSafe(string $name, string $property, mixed $value): void
    {
        @ $this->UpdateFormField($name, $property, $value);
    }

    private function getSourceMode(): string
    {
        $mode = strtolower(trim($this->isInstanceCreated() ? (string)$this->sourceModeMemo : ''));
        return $mode === self::SOURCE_MODE_BUNDLE ? self::SOURCE_MODE_BUNDLE : self::SOURCE_MODE_MQTT;
    }

    private function isBundleMode(): bool
    {
        return $this->getSourceMode() === self::SOURCE_MODE_BUNDLE;
    }

    private function getConfiguredDiscoveryPrefix(): string
    {
        $prefix = trim($this->ReadPropertyString('MQTTDiscoveryPrefix'));
        return trim($prefix, '/');
    }

    private function reconnectIoParent(int $ioParentId): array
    {
        $configuration = $this->readInstanceConfiguration($ioParentId);
        if ($configuration === null) {
            return [
                'supported' => false,
                'reason' => 'configuration_unavailable'
            ];
        }

        if (!array_key_exists('Open', $configuration)) {
            return [
                'supported' => false,
                'reason' => 'open_property_missing'
            ];
        }

        // Ein geschlossener Client Socket ist die Stilllegung der Anbindung (README, FAQ). Er bleibt geschlossen;
        // bis build 274 öffnete der Knopf ihn. Test: check-discovery-reconnect-closed-io.php.
        if ($configuration['Open'] === false) {
            return [
                'supported' => false,
                'reason' => 'io_closed'
            ];
        }

        $closeApplied = $this->setInstanceOpenState($ioParentId, false);
        usleep(300000);
        $openApplied = $this->setInstanceOpenState($ioParentId, true);

        return [
            'supported' => true,
            'close_applied' => $closeApplied,
            'open_applied' => $openApplied,
            'status_after' => $this->getInstanceStatus($ioParentId)
        ];
    }

    private function readInstanceConfiguration(int $instanceId): ?array
    {

        try {
            $configuration = IPS_GetConfiguration($instanceId);
        } catch (Throwable) {
            return null;
        }

        if (!is_string($configuration) || trim($configuration) === '') {
            return [];
        }

        try {
            $decoded = json_decode($configuration, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function setInstanceOpenState(int $instanceId, bool $open): bool
    {
        try {
            IPS_SetProperty($instanceId, 'Open', $open);
            IPS_ApplyChanges($instanceId);
        } catch (Throwable $e) {
            $this->debugExpert(__FUNCTION__, 'IO Open-Status konnte nicht gesetzt werden.', [
                'InstanceID' => $instanceId,
                'Open' => $open,
                'Error' => $e->getMessage()
            ], true);
            return false;
        }

        return true;
    }

    private function getInstanceStatus(int $instanceId): int
    {
        if (!IPS_InstanceExists($instanceId)) {
            return 0;
        }

        $instance = IPS_GetInstance($instanceId);
        return (int)($instance['InstanceStatus'] ?? 0);
    }

    private function getDiscoveryPrefix(): string
    {
        if ($this->isBundleMode()) {
            $bundlePrefix = trim((string)($this->readBundleState()['discovery_prefix'] ?? ''), '/');
            if ($bundlePrefix !== '') {
                return $bundlePrefix;
            }
        }

        return $this->getConfiguredDiscoveryPrefix();
    }

    private function decodePayload(string $payloadHex): string
    {
        $decoded = hex2bin($payloadHex);
        return $decoded === false ? '' : $decoded;
    }

    private function applyBundleMode(): void
    {
        $startedAt = microtime(true);
        $this->logPerformanceMarker(__FUNCTION__, 'start', [
            'BundlePath' => $this->ReadPropertyString('BundlePath'),
            'CurrentSessionOnly' => $this->ReadPropertyBoolean('BundleCurrentSessionOnly'),
            'ReplayTopicsOnApply' => $this->ReadPropertyBoolean('ReplayTopicsOnApply')
        ]);

        $loadStartedAt = microtime(true);
        $loadResult = $this->loadConfiguredBundle();
        $this->logPerformanceSample(__FUNCTION__ . '.loadConfiguredBundle', $loadStartedAt, [
            'Ok' => (bool)($loadResult['ok'] ?? false),
            'Status' => (int)($loadResult['status'] ?? 0)
        ], true);

        if (!($loadResult['ok'] ?? false)) {
            $state = is_array($loadResult['state'] ?? null) ? $loadResult['state'] : $this->buildDefaultBundleState();
            $this->writeBundleState($state);
            $this->clearDiscoveryRuntimeCaches();
            $this->writeMqttSessionState($this->buildBundleSessionState([], $state));
            $this->WriteAttributeString('LastMQTTMessage', '');
            $diagnosticsStartedAt = microtime(true);
            $this->updateDiagnosticsLabels();
            $this->logPerformanceSample(__FUNCTION__ . '.updateDiagnosticsLabels', $diagnosticsStartedAt, [
                'Result' => 'load_failed'
            ], true);

            if (($loadResult['status'] ?? 204) === 202) {
                $this->SetStatus(202);
                $this->logPerformanceSample(__FUNCTION__, $startedAt, [
                    'Result' => 'bundle_missing_path',
                    'Status' => 202
                ], true);
                return;
            }

            $this->SetStatus((int)($loadResult['status'] ?? 204));
            $this->logPerformanceSample(__FUNCTION__, $startedAt, [
                'Result' => 'bundle_load_failed',
                'Status' => (int)($loadResult['status'] ?? 204)
            ], true);
            return;
        }

        $bundle = is_array($loadResult['bundle'] ?? null) ? $loadResult['bundle'] : [];
        $state = is_array($loadResult['state'] ?? null) ? $loadResult['state'] : $this->buildDefaultBundleState();

        $hydrateStartedAt = microtime(true);
        $this->hydrateCachesFromBundle($bundle, $state);
        $this->logPerformanceSample(__FUNCTION__ . '.hydrateCachesFromBundle', $hydrateStartedAt, [
            'DiscoveryCount' => count($this->readDiscoveryCache()),
            'TopicPayloadCount' => count($this->readTopicPayloadCache())
        ], true);

        $this->WriteAttributeString('LastMQTTMessage', '');

        $diagnosticsStartedAt = microtime(true);
        $this->updateDiagnosticsLabels();
        $this->logPerformanceSample(__FUNCTION__ . '.updateDiagnosticsLabels', $diagnosticsStartedAt, [
            'Result' => 'bundle_loaded'
        ], true);

        $this->SetStatus(IS_ACTIVE);

        if ($this->ReadPropertyBoolean('ReplayTopicsOnApply')) {
            $replayStartedAt = microtime(true);
            $this->replayCachedTopicPayloadsToChildren();
            $this->logPerformanceSample(__FUNCTION__ . '.replayCachedTopicPayloadsToChildren', $replayStartedAt, [], true);
        }

        $this->logPerformanceSample(__FUNCTION__, $startedAt, [
            'Result' => 'bundle_loaded',
            'DiscoveryCount' => count($this->readDiscoveryCache()),
            'TopicPayloadCount' => count($this->readTopicPayloadCache())
        ], true);
    }

    private function loadConfiguredBundle(): array
    {
        $rawPath = trim($this->ReadPropertyString('BundlePath'));
        $path = $this->resolveBundlePath($rawPath);
        $state = $this->initBundleState($rawPath, $path);

        if ($rawPath === '') {
            return $this->bundleLoadFailure($state, $this->Translate('Bundle path is empty.'), 203);
        }

        $raw = $this->readBundleFile($path);
        if ($raw === null) {
            return $this->bundleLoadFailure($state, $this->Translate('Bundle file could not be read.'));
        }

        try {
            $bundle = $this->decodeBundleJson($raw);
        } catch (JsonException $e) {
            return $this->bundleLoadFailure($state, $this->Translate('Bundle is not valid JSON: ') . $e->getMessage());
        }

        if (!is_array($bundle)) {
            return $this->bundleLoadFailure($state, $this->Translate('Bundle is not a JSON object.'));
        }

        $envelopeFailure = $this->validateBundleEnvelope($bundle, $state);
        if ($envelopeFailure !== null) {
            return $envelopeFailure;
        }

        $effectivePrefix = $this->resolveBundlePrefix($bundle);
        if ($effectivePrefix === '') {
            return $this->bundleLoadFailure($state, $this->Translate('MQTT discovery prefix is empty.'), 202);
        }

        return [
            'ok' => true,
            'bundle' => $bundle,
            'state' => $this->fillBundleStateFromBundle($state, $bundle, $effectivePrefix)
        ];
    }

    private function bundleLoadFailure(array $state, string $translatedError, int $status = 204): array
    {
        $state['error'] = $translatedError;
        return [
            'ok' => false,
            'status' => $status,
            'state' => $state
        ];
    }

    private function initBundleState(string $rawPath, string $path): array
    {
        $state = $this->buildDefaultBundleState();
        $state['mode'] = self::SOURCE_MODE_BUNDLE;
        $state['path'] = $path;
        $state['configured_path'] = $rawPath;
        $state['base_path'] = $this->getDefaultBundleFixturesPath();
        $state['current_session_only'] = $this->ReadPropertyBoolean('BundleCurrentSessionOnly');

        return $state;
    }

    private function readBundleFile(string $path): ?string
    {
        $readStartedAt = microtime(true);
        $raw = @file_get_contents($path);
        $this->logPerformanceSample('loadConfiguredBundle.file_get_contents', $readStartedAt, [
            'Path' => $path,
            'Bytes' => is_string($raw) ? strlen($raw) : 0,
            'Readable' => $raw !== false
        ], true);

        return $raw === false ? null : $raw;
    }

    /**
     * @throws JsonException
     */
    private function decodeBundleJson(string $raw): mixed
    {
        $decodeStartedAt = microtime(true);
        $bundle = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->logPerformanceSample('loadConfiguredBundle.json_decode', $decodeStartedAt, [
            'TopLevelKeys' => is_array($bundle) ? count($bundle) : 0
        ], true);

        return $bundle;
    }

    private function validateBundleEnvelope(array $bundle, array $state): ?array
    {
        $format = trim((string)($bundle['format'] ?? ''));
        if ($format !== self::EXPORT_FORMAT) {
            return $this->bundleLoadFailure($state, $this->Translate('Unexpected bundle format.'));
        }

        $version = (int)($bundle['version'] ?? 0);
        if ($version !== self::EXPORT_VERSION) {
            return $this->bundleLoadFailure($state, sprintf($this->Translate('Unexpected bundle version. Expected V%d.'), self::EXPORT_VERSION));
        }

        if (!is_array($bundle['discovery_configs'] ?? null)) {
            return $this->bundleLoadFailure($state, $this->Translate('discovery_configs is missing or is not an array.'));
        }

        if (array_key_exists('topic_payloads', $bundle) && !is_array($bundle['topic_payloads'])) {
            return $this->bundleLoadFailure($state, $this->Translate('topic_payloads is not an array.'));
        }

        return null;
    }

    private function resolveBundlePrefix(array $bundle): string
    {
        $bundlePrefix = trim((string)($bundle['splitter']['discovery_prefix'] ?? ''), '/');
        $configuredPrefix = $this->getConfiguredDiscoveryPrefix();

        return $bundlePrefix !== '' ? $bundlePrefix : $configuredPrefix;
    }

    private function fillBundleStateFromBundle(array $state, array $bundle, string $effectivePrefix): array
    {
        $state['loaded'] = true;
        $state['error'] = '';
        $state['bundle_format'] = trim((string)($bundle['format'] ?? ''));
        $state['bundle_version'] = (int)($bundle['version'] ?? 0);
        $state['discovery_prefix'] = $effectivePrefix;
        $state['exported_at'] = trim((string)($bundle['exported_at'] ?? ''));
        $state['session_id'] = trim((string)($bundle['session']['id'] ?? ''));
        $state['session_started_at'] = $this->parseBundleTimestamp($bundle['session']['started_at'] ?? null);
        $state['session_active'] = (bool)($bundle['session']['active'] ?? true);
        $state['discovery_config_count'] = is_array($bundle['discovery_configs']) ? count($bundle['discovery_configs']) : 0;
        $state['topic_payload_count'] = is_array($bundle['topic_payloads'] ?? null) ? count($bundle['topic_payloads']) : 0;
        $state['source_notes'] = trim((string)($bundle['source']['notes'] ?? ''));

        return $state;
    }

    private function hydrateCachesFromBundle(array $bundle, array $state): void
    {
        $startedAt = microtime(true);
        $bundleSessionState = $this->buildBundleSessionState($bundle, $state);

        $normalizeStartedAt = microtime(true);
        $discoveryCache = $this->normalizeCacheRecords($bundle['discovery_configs'] ?? [], true);
        $runtimeCache = $this->normalizeCacheRecords($bundle['topic_payloads'] ?? [], false);
        $this->logPerformanceSample(__FUNCTION__ . '.normalizeCacheRecords', $normalizeStartedAt, [
            'DiscoveryCount' => count($discoveryCache),
            'TopicPayloadCount' => count($runtimeCache)
        ], true);

        if ($this->ReadPropertyBoolean('BundleCurrentSessionOnly')) {
            $filterStartedAt = microtime(true);
            $discoveryCache = $this->filterBundleCacheToCurrentSession($discoveryCache, $bundleSessionState);
            $runtimeCache = $this->filterBundleCacheToCurrentSession($runtimeCache, $bundleSessionState);
            $this->logPerformanceSample(__FUNCTION__ . '.filterBundleCacheToCurrentSession', $filterStartedAt, [
                'DiscoveryCount' => count($discoveryCache),
                'TopicPayloadCount' => count($runtimeCache)
            ], true);
        }

        $lookupStartedAt = microtime(true);
        $lookup = $this->buildReferencedTopicLookup($discoveryCache);
        $runtimeCache = $this->filterRuntimeCacheToReferencedTopics($runtimeCache, $lookup);
        $this->logPerformanceSample(__FUNCTION__ . '.buildLookupAndFilterRuntime', $lookupStartedAt, [
            'ReferencedTopicCount' => count($lookup),
            'TopicPayloadCount' => count($runtimeCache)
        ], true);

        $state['loaded'] = true;
        $state['discovery_config_count'] = count($discoveryCache);
        $state['topic_payload_count'] = count($runtimeCache);

        $writeStartedAt = microtime(true);
        $this->writeBundleState($state);
        // Unter der Sperre, damit ein Bündeln aus dem MQTT-Betrieb den Bundle-Stand nicht überschreibt. Wird sie
        // nicht frei, gilt das Bundle trotzdem: Es ersetzt die Zwischenspeicher ganz.
        $writeCaches = function () use ($discoveryCache, $lookup, $runtimeCache): void {
            $this->writeDiscoveryCache($discoveryCache);
            $this->writeReferencedTopicLookup($lookup);
            $this->writeTopicPayloadCache($runtimeCache);
        };
        if (!$this->runWithCacheLock($writeCaches)) {
            $writeCaches();
        }
        $this->writeMqttSessionState($bundleSessionState);
        $this->logPerformanceSample(__FUNCTION__ . '.writeAttributes', $writeStartedAt, [
            'DiscoveryCount' => count($discoveryCache),
            'ReferencedTopicCount' => count($lookup),
            'TopicPayloadCount' => count($runtimeCache)
        ], true);

        $this->logPerformanceSample(__FUNCTION__, $startedAt, [
            'DiscoveryCount' => count($discoveryCache),
            'ReferencedTopicCount' => count($lookup),
            'TopicPayloadCount' => count($runtimeCache)
        ], true);
    }

    private function filterBundleCacheToCurrentSession(array $cache, array $sessionState): array
    {
        if ((int)($sessionState['started_at'] ?? 0) <= 0 && trim((string)($sessionState['id'] ?? '')) === '') {
            return $cache;
        }

        $filtered = [];
        foreach ($cache as $topic => $record) {
            if (!is_array($record) || !$this->isBundleRecordCurrentSession($record, $sessionState)) {
                continue;
            }
            $filtered[$topic] = $record;
        }

        ksort($filtered, SORT_STRING);
        return $filtered;
    }

    private function isBundleRecordCurrentSession(array $record, array $sessionState): bool
    {
        if (!empty($record['is_current_session'])) {
            return true;
        }

        $sessionId = trim((string)($sessionState['id'] ?? ''));
        $recordSessionId = trim((string)($record['session_id'] ?? ''));
        if ($sessionId !== '' && $recordSessionId !== '') {
            return $sessionId === $recordSessionId;
        }

        $startedAt = max(0, (int)($sessionState['started_at'] ?? 0));
        $receivedAt = max(0, (int)($record['received_at'] ?? 0));
        return $startedAt > 0 && $receivedAt >= $startedAt;
    }

    private function replayCachedTopicPayloadsToChildren(): void
    {
        $records = array_values($this->readTopicPayloadCache());
        usort($records, static function (array $left, array $right): int {
            $receivedAtCompare = ((int)($left['received_at'] ?? 0)) <=> ((int)($right['received_at'] ?? 0));
            if ($receivedAtCompare !== 0) {
                return $receivedAtCompare;
            }

            return strcmp((string)($left['topic'] ?? ''), (string)($right['topic'] ?? ''));
        });

        $sent = 0;
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $topic = trim((string)($record['topic'] ?? ''), '/');
            $payload = $this->extractRecordPayload($record);
            if ($topic === '' || $payload === null || $payload === '') {
                continue;
            }

            $packet = [
                'DataID' => HAIds::DATA_MQTT_DISCOVERY_SPLITTER_TO_DEVICE,
                'Topic' => $topic,
                'Payload' => bin2hex($payload),
                'Retain' => (bool)($record['retained'] ?? false),
                'QualityOfService' => max(0, min(2, (int)($record['qos'] ?? 0)))
            ];
            $this->SendDataToChildren(json_encode($packet, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $sent++;
        }

        $this->debugExpert(__FUNCTION__, 'Bundle-Topics an Kinder erneut gesendet.', [
            'Count' => $sent
        ]);
    }

    private function clearDiscoveryRuntimeCaches(): void
    {
        // Unter der Sperre, damit ein laufendes Bündeln danach nichts zurückschreibt; leer wird es auch ohne sie.
        $clear = function (): void {
            $this->discardPendingCacheUpdates();
            $this->writeDiscoveryCache([]);
            $this->writeTopicPayloadCache([]);
            $this->writeReferencedTopicLookup([]);
        };
        if (!$this->runWithCacheLock($clear)) {
            $clear();
        }
    }

    // Mit $deviceId nur die Ankündigungen dieses Geräts (build 251): Bis build 250 bekam jedes Gerät bei jedem
    // Übernehmen alle Ankündigungen und wertete alle aus, um die eigenen zu finden. Bei 2384 Ankündigungen waren
    // das 3,3 MB und im Test 404 ms je Gerät statt 10 ms. Der Konfigurator fragt weiter ohne Geräte-ID.
    private function buildDiscoveryResponse(?string $deviceId = null): array
    {
        $discoveryRecords = $this->getDiscoveryConfigRecords();
        if ($deviceId !== null) {
            $discoveryRecords = $this->filterDiscoveryRecordsByDevice($discoveryRecords, $deviceId);
        }
        $normalizedRecords = array_values($discoveryRecords);
        $records = $this->annotateCacheRecords($normalizedRecords);
        $records = $this->sortRecordsByTopic($records);

        $topics = array_map(static fn(array $record): string => (string)($record['topic'] ?? ''), $records);
        $this->debugExpert(__FUNCTION__, 'Returning discovery config records', [
            'Count' => count($records),
            'Topics' => array_slice($topics, 0, 20)
        ]);

        // Beginn der laufenden MQTT-Sitzung (0 = keine aktive): Erst wenn sie eine Weile läuft, heißt
        // „Gerät fehlt in den Ankündigungen" wirklich „wird nicht mehr angekündigt" — direkt nach einem
        // Neustart treffen die retained Ankündigungen noch ein. Im Bundle-Modus immer 0: Eine
        // Momentaufnahme sagt nichts darüber, was heute angekündigt wird, und ihr Sitzungsbeginn ließe
        // die Frist sofort ablaufen (Blindtest 04.10.2026, Befund 4).
        $session = $this->readMqttSessionState();
        return [
            'Items' => $records,
            'Count' => count($records),
            'DiscoveryPrefix' => $this->getDiscoveryPrefix(),
            'SessionStartedAt' => (!$this->isBundleMode() && ($session['active'] ?? false)) ? max(0, (int)($session['started_at'] ?? 0)) : 0
        ];
    }

    // Die Geräte-ID kommt aus dem Parser, damit Splitter und Gerät dieselbe Zuordnung treffen. Eine Entität ohne
    // Gerät gruppiert das Gerät unter „entity:<unique_id>“; für eine solche ID gehen alle Ankündigungen ohne
    // Gerät hinaus, die Auswahl trifft dann wie bisher die Gruppierung im Gerät.
    private function filterDiscoveryRecordsByDevice(array $records, string $deviceId): array
    {
        $wanted = str_starts_with($deviceId, 'entity:') ? '' : $deviceId;
        $parser = new HAMqttDiscoveryParser($this->getDiscoveryPrefix());
        $result = [];
        foreach ($records as $topic => $record) {
            if (is_array($record) && $parser->resolveRecordDeviceId((string)($record['payload'] ?? '')) === $wanted) {
                $result[$topic] = $record;
            }
        }

        return $result;
    }

    private function buildTopicPayloadResponse(mixed $topics): array
    {
        $requestedTopics = $this->normalizeRequestedTopics($topics);
        $cache = $this->readTopicPayloadCache();
        $records = [];
        foreach ($requestedTopics as $topic) {
            $record = $cache[$topic] ?? null;
            if (!is_array($record)) {
                continue;
            }
            $records[] = $record;
        }

        $records = $this->annotateCacheRecords($records);

        $records = $this->sortRecordsByTopic($records);

        return [
            'Items' => $records,
            'Count' => count($records)
        ];
    }

    private function buildDiscoveryExportBundle(mixed $options = null): array
    {
        $normalizedOptions = $this->normalizeExportOptions($options);
        $discoveryConfigs = array_values($this->getDiscoveryConfigRecords());
        if ($normalizedOptions['current_session_only']) {
            $discoveryConfigs = $this->filterCurrentSessionRecords($discoveryConfigs);
        }
        $discoveryConfigs = $this->sortRecordsByTopic($discoveryConfigs);
        $annotatedDiscoveryConfigs = $this->annotateCacheRecords($discoveryConfigs);
        $discoveryAnalysis = $this->analyzeDiscoveryConfigRecords($discoveryConfigs);
        $topicAnalysis = $this->analyzeReferencedRuntimeTopics($discoveryConfigs);

        $topicPayloads = [];
        if ($normalizedOptions['include_topic_payloads']) {
            if ($normalizedOptions['include_all_cached_topics']) {
                $topicPayloads = $this->getAllNonDiscoveryTopicPayloadRecords();
            } else {
                $referencedTopics = $this->collectReferencedTopicsFromDiscoveryConfigs($discoveryConfigs);
                $topicPayloads = $this->buildTopicPayloadResponse($referencedTopics)['Items'];
            }

            if ($normalizedOptions['current_session_only']) {
                $topicPayloads = $this->filterCurrentSessionRecords($topicPayloads);
            }
        }

        $topicPayloads = $this->annotateCacheRecords($topicPayloads);

        $subscriptionCoverage = $this->analyzeSubscriptionCoverage($topicAnalysis['referenced_topics']);
        $coverageCheckable = in_array($subscriptionCoverage['state'], ['ok', 'gap'], true);
        $uncoveredLookup = array_fill_keys($subscriptionCoverage['uncovered'], true);
        $referencedTopicEntries = array_map(
            static function (array $entry) use ($coverageCheckable, $uncoveredLookup): array {
                $entry['subscription_covered'] = $coverageCheckable
                    ? !isset($uncoveredLookup[(string)($entry['topic'] ?? '')])
                    : null;
                return $entry;
            },
            $topicAnalysis['topic_entries']
        );

        $bundle = [
            'format' => self::EXPORT_FORMAT,
            'version' => self::EXPORT_VERSION,
            'exported_at' => date(DATE_ATOM),
            'splitter' => [
                'instance_id' => $this->InstanceID,
                'instance_name' => IPS_GetName($this->InstanceID),
                'discovery_prefix' => $this->getDiscoveryPrefix(),
                'parent_subscriptions' => $subscriptionCoverage['filters'],
                'subscription_check' => $subscriptionCoverage['state']
            ],
            'session' => $this->buildExportSessionInfo(),
            'options' => [
                'include_topic_payloads' => $normalizedOptions['include_topic_payloads'],
                'include_all_cached_topics' => $normalizedOptions['include_all_cached_topics'],
                'current_session_only' => $normalizedOptions['current_session_only']
            ],
            'source' => [
                'producer_hint' => '',
                'producer_version' => '',
                'notes' => ''
            ],
            'diagnostics' => [
                'discovery_configs' => [
                    'total' => $discoveryAnalysis['total_count'],
                    'current_session' => $discoveryAnalysis['current_count'],
                    'stale' => $discoveryAnalysis['stale_count']
                ],
                'referenced_topic_payloads' => [
                    'referenced' => $topicAnalysis['referenced_count'],
                    'current_session' => $topicAnalysis['current_count'],
                    'stale' => $topicAnalysis['stale_count'],
                    'missing' => $topicAnalysis['missing_count'],
                    'extra_cached' => $topicAnalysis['extra_count'],
                    'unsubscribed' => count($subscriptionCoverage['uncovered']),
                    'by_kind' => $topicAnalysis['by_kind_diagnostics']
                ]
            ],
            'referenced_topics' => $referencedTopicEntries,
            'extra_cached_topics' => $topicAnalysis['extra_topics'],
            'discovery_configs' => $annotatedDiscoveryConfigs,
            'topic_payloads' => $topicPayloads,
            'stats' => [
                'discovery_config_count' => count($annotatedDiscoveryConfigs),
                'topic_payload_count' => count($topicPayloads)
            ]
        ];

        $this->debugExpert(__FUNCTION__, 'Built discovery export bundle', [
            'DiscoveryConfigCount' => $bundle['stats']['discovery_config_count'],
            'TopicPayloadCount' => $bundle['stats']['topic_payload_count'],
            'Options' => $bundle['options']
        ]);

        return $bundle;
    }

    private function getDiscoveryConfigRecords(): array
    {
        $prefix = $this->getDiscoveryPrefix();
        $result = [];
        foreach ($this->readDiscoveryCache() as $topic => $record) {
            if (!is_array($record) || !$this->isDiscoveryConfigTopic((string)$topic, $prefix)) {
                continue;
            }
            $result[$topic] = $record;
        }

        return $result;
    }

    private function getAllNonDiscoveryTopicPayloadRecords(): array
    {
        $records = array_values($this->readTopicPayloadCache());

        $records = $this->sortRecordsByTopic($records);

        return $records;
    }

    private function sortRecordsByTopic(array $records): array
    {
        usort($records, static function (array $left, array $right): int {
            return strcmp((string)($left['topic'] ?? ''), (string)($right['topic'] ?? ''));
        });

        return $records;
    }

    // Läuft nur unter der Sperre der Zwischenspeicher (Review 26.11.2026 Befund 1). Bündelt gerade ein anderer
    // Thread, entfällt das Aufräumen bis zum nächsten ApplyChanges; es entfernt nur, was ohnehin nicht gebraucht wird.
    private function pruneCaches(): void
    {
        $startedAt = microtime(true);
        $this->logPerformanceMarker(__FUNCTION__, 'start');
        $discoveryCount = 0;
        $locked = $this->runWithCacheLock(function () use (&$discoveryCount): void {
            $discoveryCache = $this->getDiscoveryConfigRecords();
            $discoveryCount = count($discoveryCache);
            $this->writeDiscoveryCache($discoveryCache);
            $this->logPerformanceMarker('pruneCaches', 'before_syncReferencedRuntimeTopicState', [
                'DiscoveryCount' => $discoveryCount
            ]);
            $this->syncReferencedRuntimeTopicState($discoveryCache);
            $this->logPerformanceMarker('pruneCaches', 'after_syncReferencedRuntimeTopicState', [
                'DiscoveryCount' => $discoveryCount
            ]);
        });
        if (!$locked) {
            $this->debugExpert(__FUNCTION__, 'Zwischenspeicher gerade belegt, Aufräumen übersprungen.', [], true);
            return;
        }
        $this->logPerformanceSample(__FUNCTION__, $startedAt, [
            'DiscoveryCount' => $discoveryCount
        ]);
    }

    private function isDiscoveryConfigTopic(string $topic, ?string $prefix = null): bool
    {
        $topic = trim($topic, '/');
        if ($topic === '') {
            return false;
        }

        $prefix = trim($prefix ?? $this->getDiscoveryPrefix(), '/');
        if ($prefix === '') {
            return false;
        }

        return str_starts_with($topic, $prefix . '/') && str_ends_with($topic, '/config');
    }

    private function readDiscoveryCache(): array
    {
        $this->flushPendingCacheUpdates();
        $decoded = $this->readJsonAttributeArraySafe(self::ATTRIBUTE_DISCOVERY_CACHE);

        return $this->normalizeCacheRecords($decoded, true);
    }

    private function readTopicPayloadCache(): array
    {
        $this->flushPendingCacheUpdates();
        $decoded = $this->readJsonAttributeArraySafe(self::ATTRIBUTE_TOPIC_PAYLOAD_CACHE);

        return $this->normalizeCacheRecords($decoded, false);
    }

    private function writeDiscoveryCache(array $cache): void
    {
        $this->writeJsonAttributeIfChanged(self::ATTRIBUTE_DISCOVERY_CACHE, $cache);
    }

    private function writeTopicPayloadCache(array $cache): void
    {
        $this->writeJsonAttributeIfChanged(self::ATTRIBUTE_TOPIC_PAYLOAD_CACHE, $cache);
    }

    private function readReferencedTopicLookup(): array
    {
        $this->flushPendingCacheUpdates();
        $decoded = $this->readJsonAttributeArraySafe(self::ATTRIBUTE_REFERENCED_TOPIC_LOOKUP);

        $result = [];
        foreach ($decoded as $topic => $enabled) {
            if (!is_string($topic) || !$enabled || trim($topic, '/') === '') {
                continue;
            }
            $result[trim($topic, '/')] = true;
        }

        ksort($result, SORT_STRING);
        return $result;
    }

    private function writeReferencedTopicLookup(array $lookup): void
    {
        ksort($lookup, SORT_STRING);
        $this->writeJsonAttributeIfChanged(self::ATTRIBUTE_REFERENCED_TOPIC_LOOKUP, $lookup);
    }

    private function buildDefaultBundleState(): array
    {
        return [
            'mode' => self::SOURCE_MODE_MQTT,
            'loaded' => false,
            'path' => '',
            'configured_path' => '',
            'base_path' => $this->getDefaultBundleFixturesPath(),
            'error' => '',
            'bundle_format' => '',
            'bundle_version' => 0,
            'discovery_prefix' => '',
            'exported_at' => '',
            'session_id' => '',
            'session_started_at' => 0,
            'session_active' => false,
            'discovery_config_count' => 0,
            'topic_payload_count' => 0,
            'current_session_only' => false,
            'source_notes' => ''
        ];
    }

    private function readBundleState(): array
    {
        $decoded = $this->readJsonAttributeArraySafe(self::ATTRIBUTE_BUNDLE_STATE);

        return [
            'mode' => trim((string)($decoded['mode'] ?? self::SOURCE_MODE_MQTT)),
            'loaded' => (bool)($decoded['loaded'] ?? false),
            'path' => trim((string)($decoded['path'] ?? '')),
            'configured_path' => trim((string)($decoded['configured_path'] ?? '')),
            'base_path' => trim((string)($decoded['base_path'] ?? $this->getDefaultBundleFixturesPath())),
            'error' => trim((string)($decoded['error'] ?? '')),
            'bundle_format' => trim((string)($decoded['bundle_format'] ?? '')),
            'bundle_version' => max(0, (int)($decoded['bundle_version'] ?? 0)),
            'discovery_prefix' => trim((string)($decoded['discovery_prefix'] ?? '')),
            'exported_at' => trim((string)($decoded['exported_at'] ?? '')),
            'session_id' => trim((string)($decoded['session_id'] ?? '')),
            'session_started_at' => max(0, (int)($decoded['session_started_at'] ?? 0)),
            'session_active' => (bool)($decoded['session_active'] ?? false),
            'discovery_config_count' => max(0, (int)($decoded['discovery_config_count'] ?? 0)),
            'topic_payload_count' => max(0, (int)($decoded['topic_payload_count'] ?? 0)),
            'current_session_only' => (bool)($decoded['current_session_only'] ?? false),
            'source_notes' => trim((string)($decoded['source_notes'] ?? ''))
        ];
    }

    private function writeBundleState(array $state): void
    {
        $normalized = $this->buildDefaultBundleState();
        foreach ($normalized as $key => $_value) {
            if (array_key_exists($key, $state)) {
                $normalized[$key] = $state[$key];
            }
        }

        $this->WriteAttributeString(
            self::ATTRIBUTE_BUNDLE_STATE,
            json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    private function syncReferencedRuntimeTopicState(array $discoveryCache): void
    {
        $lookup = $this->buildReferencedTopicLookup($discoveryCache);
        $this->writeReferencedTopicLookup($lookup);
        $this->writeTopicPayloadCache($this->filterRuntimeCacheToReferencedTopics($this->readTopicPayloadCache(), $lookup));
    }

    private function buildReferencedTopicLookup(array $discoveryCache): array
    {
        $lookup = [];
        foreach ($this->collectReferencedTopicsFromDiscoveryConfigs(array_values($discoveryCache)) as $topic) {
            $topic = trim($topic, '/');
            if ($topic === '') {
                continue;
            }
            $lookup[$topic] = true;
        }

        ksort($lookup, SORT_STRING);
        return $lookup;
    }

    private function filterRuntimeCacheToReferencedTopics(array $runtimeCache, array $referencedTopicLookup): array
    {
        $filtered = [];
        foreach ($runtimeCache as $topic => $record) {
            $topic = trim((string)$topic, '/');
            if ($topic === '' || !isset($referencedTopicLookup[$topic])) {
                continue;
            }
            $filtered[$topic] = $record;
        }

        ksort($filtered, SORT_STRING);
        return $filtered;
    }

    private function normalizeRequestedTopics(mixed $topics): array
    {
        if (!is_array($topics)) {
            return [];
        }

        $result = [];
        foreach ($topics as $topic) {
            if (!is_string($topic)) {
                continue;
            }
            $topic = trim($topic, '/');
            if ($topic === '') {
                continue;
            }
            $result[$topic] = true;
        }

        return array_keys($result);
    }

    /**
     * Berechnet die Diagnose-Analysen genau einmal und liefert Captions plus Stale-Flag.
     * Bewusst gebündelt, damit getDiscoveryConfigRecords()/analyzeDiscoveryConfigRecords()
     * pro Refresh nicht mehrfach laufen (Diagnose-Refresh blockiert den Instanz-Thread).
     */
    private function buildDiagnosticsState(): array
    {
        $discoveryRecords = array_values($this->getDiscoveryConfigRecords());
        $discoveryAnalysis = $this->analyzeDiscoveryConfigRecords($discoveryRecords);
        $topicAnalysis = $this->analyzeReferencedRuntimeTopics($discoveryRecords);
        $subscriptionCoverage = $this->analyzeSubscriptionCoverage($topicAnalysis['referenced_topics'] ?? []);

        return [
            'captions' => $this->buildDiagnosticsCaptions($discoveryAnalysis, $topicAnalysis, $subscriptionCoverage),
            'has_stale' => ((int)($discoveryAnalysis['stale_count'] ?? 0)) > 0,
            'has_subscription_gap' => $subscriptionCoverage['state'] === 'gap'
        ];
    }

    private function buildDiagnosticsCaptions(array $discoveryAnalysis, array $topicAnalysis, array $subscriptionCoverage): array
    {
        $instance = IPS_GetInstance($this->InstanceID);
        $instanceStatus = (int)($instance['InstanceStatus'] ?? 0);
        $bundleState = $this->readBundleState();
        $sourceMode = $this->getSourceMode();

        $last = $this->ReadAttributeString('LastMQTTMessage');
        if ($last === '') {
            $last = $this->Translate('never');
        }

        $parent = $this->buildCurrentParentDebugContext();
        $parentId = (int)($parent['ParentID'] ?? 0);
        $parentStatus = (int)($parent['ParentStatus'] ?? 0);
        $parentName = (string)($parent['ParentName'] ?? '');

        $statusName = $this->getInstanceStatusName($parentStatus);
        $nameSuffix = $parentName !== '' ? ' (' . $parentName . ')' : '';
        $statusSuffix = $statusName !== '' ? ' (' . $statusName . ')' : '';

        $sourceCaption = $sourceMode === self::SOURCE_MODE_BUNDLE
            ? $this->Translate('Source: Bundle')
            : $this->Translate('Source: MQTT');
        if ($sourceMode === self::SOURCE_MODE_BUNDLE && !$bundleState['loaded']) {
            $sourceCaption .= ' | ' . $this->Translate('Error');
        }

        $bundleCaption = $this->Translate('Bundle: inactive');
        if ($sourceMode === self::SOURCE_MODE_BUNDLE) {
            if ($bundleState['loaded']) {
                $bundleName = $bundleState['path'] !== '' ? pathinfo($bundleState['path'], PATHINFO_BASENAME) : '-';
                $bundleExport = $bundleState['exported_at'] !== '' ? $bundleState['exported_at'] : '-';
                $sessionFilter = $bundleState['current_session_only'] ? ' | ' . $this->Translate('current session only') : '';
                $bundleCaption = sprintf(
                    $this->Translate('Bundle: loaded | %s | Export %s | Discovery configs %d | Topics %d%s'),
                    $bundleName,
                    $bundleExport,
                    (int)$bundleState['discovery_config_count'],
                    (int)$bundleState['topic_payload_count'],
                    $sessionFilter
                );
            } else {
                $bundleCaption = $this->Translate('Bundle: error | ') . ($bundleState['error'] !== '' ? $bundleState['error'] : $this->Translate('not loaded'));
            }
        }

        $bundleBasePathCaption = $this->Translate('Default bundle path: ') . ($bundleState['base_path'] !== '' ? $bundleState['base_path'] : $this->getDefaultBundleFixturesPath());

        $parentCaption = $this->Translate('MQTT Parent: ') . $parentId . $nameSuffix . ' | ' . $this->Translate('Status') . ' ' . $parentStatus . $statusSuffix;
        if ($sourceMode === self::SOURCE_MODE_BUNDLE) {
            $parentCaption .= ' | ' . $this->Translate('not used in bundle mode');
        }

        $sessionLabel = $sourceMode === self::SOURCE_MODE_BUNDLE
            ? $this->Translate('Bundle Session: ')
            : $this->Translate('MQTT Session: ');

        return [
            'DiagInstance' => $this->Translate('Instance: ') . $this->InstanceID . ' | ' . $this->Translate('Status') . ' ' . $instanceStatus,
            'BundleBasePathInfo' => $bundleBasePathCaption,
            'DiagSource' => $sourceCaption,
            'DiagParent' => $parentCaption,
            'DiagSession' => $sessionLabel . $this->buildSessionCaption(),
            'DiagBundle' => $bundleCaption,
            'LastMQTTMessage' => $this->Translate('Last MQTT message: ') . $last,
            'DiagDiscovery' => sprintf(
                $this->Translate('MQTT Discovery Prefix: %s | Discovery configs total/current/stale: %d/%d/%d'),
                $this->getDiscoveryPrefix(),
                $discoveryAnalysis['total_count'],
                $discoveryAnalysis['current_count'],
                $discoveryAnalysis['stale_count']
            ),
            'DiagDiscoveryPreview' => $this->Translate('Stale discovery topics: ') . $this->buildTopicPreview($discoveryAnalysis['stale_topics']),
            'DiagTopicPayloads' => sprintf(
                $this->Translate('Referenced runtime topics total/current/stale/missing: %d/%d/%d/%d'),
                $topicAnalysis['referenced_count'],
                $topicAnalysis['current_count'],
                $topicAnalysis['stale_count'],
                $topicAnalysis['missing_count']
            ),
            'DiagTopicPreview' => $this->Translate('Missing/stale runtime topics: ') . $this->buildCombinedTopicIssuePreview(
                $topicAnalysis['missing_topics'],
                $topicAnalysis['stale_topics']
            ),
            'DiagSubscriptionGap' => $this->buildSubscriptionGapCaption($subscriptionCoverage)
        ];
    }

    private function buildSubscriptionGapCaption(array $subscriptionCoverage): string
    {
        return match ($subscriptionCoverage['state']) {
            'gap' => sprintf(
                $this->Translate('Unsubscribed referenced topics: %d (suggested subscription: %s)'),
                count($subscriptionCoverage['uncovered']),
                implode(', ', $subscriptionCoverage['suggestions'])
            ),
            'ok' => $this->Translate('Unsubscribed referenced topics: none'),
            default => $this->Translate('Unsubscribed referenced topics: not verifiable')
        };
    }

    private function isTopicStatisticsEnabled(): bool
    {
        return (bool)@$this->ReadPropertyBoolean('EnableTopicStatistics');
    }

    private function applyTopicStatisticsConfiguration(): void
    {
        $enabled = $this->isTopicStatisticsEnabled();
        // Fenster bei jedem ApplyChanges neu starten und Zähler leeren.
        $this->SetBuffer(self::BUFFER_TOPIC_STATS_COUNTS, '');
        $this->SetBuffer(self::BUFFER_TOPIC_STATS_START, $enabled ? (string)time() : '');

        if (!$enabled) {
            $this->SetTimerInterval(self::TIMER_TOPIC_STATS, 0);
            return;
        }

        $minutes = max(1, (int)@$this->ReadPropertyInteger('TopicStatisticsIntervalMinutes'));
        $this->SetTimerInterval(self::TIMER_TOPIC_STATS, $minutes * 60 * 1000);
    }

    private function recordTopicStatistic(string $topic, int $payloadBytes): void
    {
        if (HATopicStatistics::keyForTopic($topic) === '') {
            return;
        }
        // Fensterstart faul setzen, falls ApplyChanges ihn (noch) nicht gesetzt hat.
        if ($this->GetBuffer(self::BUFFER_TOPIC_STATS_START) === '') {
            $this->SetBuffer(self::BUFFER_TOPIC_STATS_START, (string)time());
        }
        $counts = HATopicStatistics::record($this->loadTopicStatsCounts(), $topic, $payloadBytes);
        $this->SetBuffer(self::BUFFER_TOPIC_STATS_COUNTS, json_encode($counts, JSON_THROW_ON_ERROR));
    }

    private function loadTopicStatsCounts(): array
    {
        return HATopicStatistics::decodeCounts($this->GetBuffer(self::BUFFER_TOPIC_STATS_COUNTS));
    }

    /** @noinspection PhpUnused */
    public function DumpTopicStatistics(): void
    {
        if (!$this->isInstanceCreated()) {
            return;
        }
        $now = time();
        $startedAt = (int)$this->GetBuffer(self::BUFFER_TOPIC_STATS_START);
        $elapsed = $startedAt > 0 ? max(1, $now - $startedAt) : 0;
        $counts = $this->loadTopicStatsCounts();
        $this->SetBuffer(self::BUFFER_TOPIC_STATS_COUNTS, '');
        $this->SetBuffer(self::BUFFER_TOPIC_STATS_START, (string)$now);

        $aggregate = HATopicStatistics::aggregate($counts);
        if ($aggregate['total'] === 0) {
            $this->SendDebug('TopicStats', sprintf('Fenster %ds | total=0 (keine Messages)', $elapsed), 0);
            return;
        }

        $this->SendDebug('TopicStats', HATopicStatistics::formatHeader($aggregate, $elapsed), 0);
        $rank = 0;
        foreach ($aggregate['devices'] as $deviceKey => $entry) {
            if (++$rank > HATopicStatistics::TOP_DEVICES_DEBUG) {
                $this->SendDebug('TopicStats', sprintf('  ... (%d weitere Geräte)', count($aggregate['devices']) - HATopicStatistics::TOP_DEVICES_DEBUG), 0);
                break;
            }
            $this->SendDebug('TopicStats', HATopicStatistics::formatDeviceRow((string)$deviceKey, $entry, $elapsed), 0);
        }
        // Größte Datenlieferanten je Entität: macht einzelne "fette" Topics (Attribut-JSON, Token, Listen)
        // sichtbar, die in der reinen Nachrichtenzahl untergehen.
        $this->SendDebug('TopicStats', 'Top-Entitäten nach Bytes:', 0);
        foreach ($aggregate['topEntitiesByBytes'] as $entityKey => $entry) {
            $this->SendDebug('TopicStats', HATopicStatistics::formatDeviceRow((string)$entityKey, $entry, $elapsed), 0);
        }

        // Kopfzeile + Top-Geräte + Bytes-Spitzenreiter zusätzlich als eine kompakte Zeile ins persistente
        // Symcon-Log (auswertbar ohne Debugfenster, z. B. aus einer eingesandten Logdatei) — analog Performance-Fenster.
        $this->LogMessage(HATopicStatistics::formatLogLine($aggregate, $elapsed), KL_NOTIFY);
    }

    private function isPerformanceLogEnabled(): bool
    {
        return (bool)@$this->ReadPropertyBoolean('EnablePerformanceLog');
    }

    private function logPerformanceSample(string $scope, float $startedAt, array $context = [], bool $force = false): void
    {
        if (!$this->isPerformanceLogEnabled()) {
            return;
        }

        $this->emitPerformanceDebug($scope, ['elapsed_ms' => round((microtime(true) - $startedAt) * 1000.0, 3)] + $context);
    }

    private function logPerformanceMarker(string $scope, string $phase, array $context = []): void
    {
        if (!$this->isPerformanceLogEnabled()) {
            return;
        }

        $this->emitPerformanceDebug($scope, ['phase' => $phase] + $context);
    }

    private function emitPerformanceDebug(string $scope, array $context): void
    {
        $this->SendDebug('Performance', $scope . ' | ' . json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0);
    }

    /**
     * Wendet nur die günstige, strukturelle Feldsichtbarkeit (Bundle-Modus) auf das Formular an, ohne die
     * teure Diagnose (buildDiagnosticsState) auszuführen. Captions bleiben auf den Defaults aus form.json und
     * werden kurz nach dem Öffnen per Timer (RefreshDiscoveryDiagnostics -> updateDiagnosticsLabels) gefüllt.
     */
    private function applyStaticFormState(array &$form): void
    {
        $isBundleMode = $this->isBundleMode();
        $hasStaleDiscovery = false;
        if (isset($form['elements']) && is_array($form['elements'])) {
            $this->applyFormItemsState($form['elements'], $isBundleMode, $hasStaleDiscovery);
        }
        foreach ($form['actions'] as &$action) {
            if (!isset($action['items']) || !is_array($action['items'])) {
                continue;
            }

            $this->applyFormItemsState($action['items'], $isBundleMode, $hasStaleDiscovery);
        }
        unset($action);
    }

    private function applyFormItemsState(array &$items, bool $isBundleMode, bool $hasStaleDiscovery): void
    {
        $bundleOnlyFields = [
            'BundlePanel',
            'ButtonReloadBundle',
            'ButtonReplayBundleTopics'
        ];

        foreach ($items as &$item) {
            if (isset($item['items']) && is_array($item['items'])) {
                $this->applyFormItemsState($item['items'], $isBundleMode, $hasStaleDiscovery);
            }

            $name = (string)($item['name'] ?? '');
            if ($name !== '' && in_array($name, $bundleOnlyFields, true)) {
                $item['visible'] = $isBundleMode;
            }

            if ($name === 'ButtonReconnectMqttIo') {
                $item['visible'] = !$isBundleMode;
            }
            if ($name === 'ButtonReplayBundleTopics') {
                $item['enabled'] = $isBundleMode;
            }
            if ($name === 'DiagDiscoveryAlert') {
                $item['visible'] = $hasStaleDiscovery;
            }
            if ($name === 'ButtonRemoveStaleDiscovery') {
                $item['visible'] = $hasStaleDiscovery && !$isBundleMode;
            }
        }
        unset($item);
    }

    private function normalizeExportOptions(mixed $options): array
    {
        if (!is_array($options)) {
            $options = [];
        }

        return [
            'include_topic_payloads' => !array_key_exists('include_topic_payloads', $options) || $options['include_topic_payloads'],
            'include_all_cached_topics' => (bool)($options['include_all_cached_topics'] ?? false),
            'current_session_only' => (bool)($options['current_session_only'] ?? false)
        ];
    }

    private function filterCurrentSessionRecords(array $records): array
    {
        $sessionState = $this->readMqttSessionState();
        $filtered = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            if (!$this->isRecordCurrentSession($record, $sessionState)) {
                continue;
            }

            $filtered[] = $record;
        }

        return $filtered;
    }

    private function collectReferencedTopicsFromDiscoveryConfigs(array $records): array
    {
        $descriptors = $this->collectReferencedTopicDescriptorsFromDiscoveryConfigs($records);
        return array_column($descriptors, 'topic');
    }

    private function collectReferencedTopicDescriptorsFromDiscoveryConfigs(array $records): array
    {
        $topics = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $payload = $record['payload'] ?? null;
            if (!is_string($payload) || trim($payload) === '') {
                continue;
            }

            try {
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            $baseTopic = null;
            if (is_array($decoded)) {
                $baseTopic = $this->normalizeRelativeTopicBase($decoded['~'] ?? null);
                $this->collectDeviceAutomationTopics($decoded, $topics, $baseTopic);
                $this->collectAvailabilityTopics($decoded['availability'] ?? null, $topics, $baseTopic);
            }
            $this->collectTopicsFromDecodedPayload($decoded, $topics, $baseTopic ?? null);
        }

        $normalizedTopics = [];
        foreach (array_keys($topics) as $topic) {
            $topic = trim((string)$topic, '/');
            if ($topic === '' || $this->isDiscoveryConfigTopic($topic)) {
                continue;
            }
            $normalizedTopics[$topic] = array_keys($topics[$topic]);
            sort($normalizedTopics[$topic], SORT_STRING);
        }

        ksort($normalizedTopics, SORT_STRING);

        $result = [];
        foreach ($normalizedTopics as $topic => $kinds) {
            $result[] = [
                'topic' => $topic,
                'kinds' => $kinds,
                'primary_kind' => $kinds[0] ?? 'state'
            ];
        }

        return $result;
    }

    private function collectDeviceAutomationTopics(array $decoded, array &$topics, ?string $baseTopic = null): void
    {
        if (($decoded['automation_type'] ?? null) !== 'trigger') {
            return;
        }

        $topic = $this->resolveRelativeTopicReference($decoded['topic'] ?? null, $baseTopic);
        if ($topic === null) {
            return;
        }

        $this->addReferencedTopic($topics, $topic, 'event');

        if (!str_contains($topic, '/')) {
            return;
        }

        $segments = explode('/', $topic);
        $field = trim((string)end($segments));
        if ($field === '' || !preg_match('/^\w+$/', $field) || !str_ends_with($topic, '/' . $field)) {
            return;
        }

        $fallbackTopic = substr($topic, 0, -strlen('/' . $field));
        if ($fallbackTopic !== '') {
            $this->addReferencedTopic($topics, $fallbackTopic, 'event');
        }
    }

    private function collectAvailabilityTopics(mixed $availability, array &$topics, ?string $baseTopic = null): void
    {
        if (!is_array($availability)) {
            return;
        }

        foreach ($availability as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $topic = $this->resolveRelativeTopicReference($entry['topic'] ?? null, $baseTopic);
            if ($topic === null) {
                continue;
            }

            $this->addReferencedTopic($topics, $topic, 'availability');
        }
    }

    private function normalizeCacheRecords(mixed $cache, bool $discoveryCache): array
    {
        if (!is_array($cache)) {
            return [];
        }

        $result = [];
        foreach ($cache as $topic => $record) {
            $normalizedTopic = is_string($topic) ? $topic : '';
            $normalizedRecord = $this->normalizeCacheRecord($normalizedTopic, $record, $discoveryCache);
            if ($normalizedRecord === null) {
                continue;
            }

            $result[$normalizedRecord['topic']] = $normalizedRecord;
        }

        ksort($result, SORT_STRING);
        return $result;
    }

    private function normalizeCacheRecord(string $fallbackTopic, mixed $record, bool $discoveryCache): ?array
    {
        if (is_string($record)) {
            $record = [
                'topic' => $fallbackTopic,
                'payload' => $record
            ];
        }

        if (!is_array($record)) {
            return null;
        }

        $topic = trim((string)($record['topic'] ?? $fallbackTopic), '/');
        if ($topic === '') {
            return null;
        }

        if ($this->isDiscoveryConfigTopic($topic) !== $discoveryCache) {
            return null;
        }

        $payload = array_key_exists('payload', $record) ? (string)$record['payload'] : '';
        if (trim($payload) === '') {
            return null;
        }

        $normalized = [
            'topic' => $topic,
            'payload' => $payload,
            'received_at' => max(0, (int)($record['received_at'] ?? 0))
        ];

        if (!empty($record['payload_is_binary'])) {
            $normalized['payload_is_binary'] = true;
            $normalized['payload_bytes'] = max(0, (int)($record['payload_bytes'] ?? 0));
            $payloadBase64 = trim((string)($record['payload_base64'] ?? ''));
            if ($payloadBase64 !== '') {
                $normalized['payload_base64'] = $payloadBase64;
            }
        }

        $sessionId = trim((string)($record['session_id'] ?? ''));
        if ($sessionId !== '') {
            $normalized['session_id'] = $sessionId;
        }

        $normalized = $this->applyTransportMetadata($normalized, $record);

        if (array_key_exists('is_current_session', $record)) {
            $normalized['is_current_session'] = (bool)$record['is_current_session'];
        }

        return $normalized;
    }

    private function createCacheRecord(string $topic, string $payload, array $metadata, bool $allowBinarySummary, int $receivedAt, string $sessionId): ?array
    {
        $storedPayload = $this->normalizePayloadForCache($payload, $allowBinarySummary);
        if ($storedPayload === null) {
            return null;
        }

        $record = [
            'topic' => $topic,
            'payload' => $storedPayload['payload'],
            'received_at' => $receivedAt
        ];

        if (!empty($storedPayload['payload_is_binary'])) {
            $record['payload_is_binary'] = true;
            $record['payload_bytes'] = (int)$storedPayload['payload_bytes'];
            $record['payload_base64'] = (string)$storedPayload['payload_base64'];
        }

        $sessionId = trim($sessionId);
        if ($sessionId !== '') {
            $record['session_id'] = $sessionId;
        }

        return $this->applyTransportMetadata($record, $metadata);
    }

    /**
     * Übernimmt die MQTT-Transport-Metadaten (retained inkl. retain-Alias, qos, direction) aus
     * $source in $target. Nicht gesetzte bzw. null-Werte werden ausgelassen, qos wird auf 0..2 begrenzt.
     */
    private function applyTransportMetadata(array $target, array $source): array
    {
        $retained = $source['retained'] ?? $source['retain'] ?? null;
        if ($retained !== null) {
            $target['retained'] = (bool)$retained;
        }

        if (($source['qos'] ?? null) !== null) {
            $target['qos'] = max(0, min(2, (int)$source['qos']));
        }

        $direction = strtolower(trim((string)($source['direction'] ?? '')));
        if ($direction === 'rx' || $direction === 'tx') {
            $target['direction'] = $direction;
        }

        return $target;
    }

    private function isEquivalentCacheRecord(mixed $left, mixed $right): bool
    {
        if (!is_array($left) || !is_array($right)) {
            return false;
        }

        // Identical MQTT messages should not keep churning the attribute cache. Session-bound metadata
        // still counts as a real change, but volatile timestamps alone do not.
        return $this->buildCacheRecordSignature($left) === $this->buildCacheRecordSignature($right);
    }

    private function buildCacheRecordSignature(array $record): array
    {
        $direction = strtolower(trim((string)($record['direction'] ?? '')));
        if ($direction !== 'rx' && $direction !== 'tx') {
            $direction = '';
        }

        return [
            'topic' => trim((string)($record['topic'] ?? ''), '/'),
            'payload' => (string)($record['payload'] ?? ''),
            'payload_is_binary' => (bool)($record['payload_is_binary'] ?? false),
            'payload_bytes' => max(0, (int)($record['payload_bytes'] ?? 0)),
            'payload_base64' => trim((string)($record['payload_base64'] ?? '')),
            'session_id' => trim((string)($record['session_id'] ?? '')),
            'retained' => array_key_exists('retained', $record) ? (bool)$record['retained'] : null,
            'qos' => array_key_exists('qos', $record) ? max(0, min(2, (int)$record['qos'])) : null,
            'direction' => $direction
        ];
    }

    private function normalizePayloadForCache(string $payload, bool $allowBinarySummary): ?array
    {
        if (trim($payload) === '') {
            return null;
        }

        if ($this->isValidUtf8String($payload)) {
            return ['payload' => $payload];
        }

        if (!$allowBinarySummary) {
            return null;
        }

        return [
            'payload' => '[binary payload base64]',
            'payload_is_binary' => true,
            'payload_bytes' => strlen($payload),
            'payload_base64' => base64_encode($payload)
        ];
    }

    private function extractRecordPayload(array $record): ?string
    {
        if (!empty($record['payload_is_binary'])) {
            $payloadBase64 = trim((string)($record['payload_base64'] ?? ''));
            if ($payloadBase64 === '') {
                return null;
            }

            $decoded = base64_decode($payloadBase64, true);
            return $decoded === false ? null : $decoded;
        }

        return (string)($record['payload'] ?? '');
    }

    private function isValidUtf8String(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }

    private function writeJsonAttributeIfChanged(string $attribute, array $value): void
    {
        $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->ReadAttributeString($attribute) === $encoded) {
            return;
        }

        $this->WriteAttributeString($attribute, $encoded);
    }

    private function annotateCacheRecords(array $records): array
    {
        $sessionState = $this->readMqttSessionState();
        $annotated = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $record['is_current_session'] = $this->isRecordCurrentSession($record, $sessionState);
            $annotated[] = $record;
        }

        return $annotated;
    }

    private function analyzeDiscoveryConfigRecords(?array $records = null): array
    {
        $records = $records ?? array_values($this->getDiscoveryConfigRecords());
        $sessionState = $this->readMqttSessionState();
        $staleTopics = [];
        $currentCount = 0;

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            if ($this->isRecordCurrentSession($record, $sessionState)) {
                $currentCount++;
                continue;
            }

            $topic = trim((string)($record['topic'] ?? ''), '/');
            if ($topic !== '') {
                $staleTopics[] = $topic;
            }
        }

        sort($staleTopics, SORT_STRING);

        return [
            'total_count' => count($records),
            'current_count' => $currentCount,
            'stale_count' => count($staleTopics),
            'stale_topics' => $staleTopics
        ];
    }

    private function analyzeReferencedRuntimeTopics(?array $discoveryConfigs = null): array
    {
        $discoveryConfigs = $discoveryConfigs ?? array_values($this->getDiscoveryConfigRecords());
        $topicDescriptors = $this->collectReferencedTopicDescriptorsFromDiscoveryConfigs($discoveryConfigs);
        $referencedTopics = array_column($topicDescriptors, 'topic');
        $referencedLookup = array_fill_keys($referencedTopics, true);
        $runtimeCache = $this->readTopicPayloadCache();
        $sessionState = $this->readMqttSessionState();

        ['current' => $currentTopics, 'stale' => $staleTopics, 'missing' => $missingTopics] = $this->classifyReferencedTopicsByCacheStatus($referencedTopics, $runtimeCache, $sessionState);

        $extraTopics = [];
        foreach (array_keys($runtimeCache) as $topic) {
            if (!isset($referencedLookup[$topic])) {
                $extraTopics[] = $topic;
            }
        }

        sort($extraTopics, SORT_STRING);

        $topicEntries = [];
        foreach ($topicDescriptors as $descriptor) {
            $topic = (string)($descriptor['topic'] ?? '');
            if ($topic === '') {
                continue;
            }

            $record = $runtimeCache[$topic] ?? null;
            $hasPayload = is_array($record);
            $isCurrentSession = $hasPayload && $this->isRecordCurrentSession($record, $sessionState);
            if (!$hasPayload) {
                $status = 'missing';
            } elseif ($isCurrentSession) {
                $status = 'current';
            } else {
                $status = 'stale';
            }

            $topicEntries[] = [
                'topic' => $topic,
                'kinds' => is_array($descriptor['kinds'] ?? null) ? array_values($descriptor['kinds']) : [],
                'primary_kind' => (string)($descriptor['primary_kind'] ?? 'state'),
                'status' => $status,
                'is_current_session' => $isCurrentSession,
                'has_payload' => $hasPayload
            ];
        }

        $topicsByKind = [];
        foreach ($topicDescriptors as $descriptor) {
            foreach (($descriptor['kinds'] ?? []) as $kind) {
                if (!is_string($kind) || $kind === '') {
                    continue;
                }

                $topicsByKind[$kind][(string)$descriptor['topic']] = true;
            }
        }
        ksort($topicsByKind, SORT_STRING);

        $byKindDiagnostics = [];
        foreach ($topicsByKind as $kind => $topicLookup) {
            $kindTopics = array_keys($topicLookup);
            sort($kindTopics, SORT_STRING);
            $classified = $this->classifyReferencedTopicsByCacheStatus($kindTopics, $runtimeCache, $sessionState);
            $byKindDiagnostics[$kind] = [
                'referenced' => count($kindTopics),
                'current_session' => count($classified['current']),
                'stale' => count($classified['stale']),
                'missing' => count($classified['missing'])
            ];
        }

        return [
            'referenced_count' => count($referencedTopics),
            'current_count' => count($currentTopics),
            'stale_count' => count($staleTopics),
            'missing_count' => count($missingTopics),
            'extra_count' => count($extraTopics),
            'topic_entries' => $topicEntries,
            'referenced_topics' => $referencedTopics,
            'current_topics' => $currentTopics,
            'stale_topics' => $staleTopics,
            'missing_topics' => $missingTopics,
            'extra_topics' => $extraTopics,
            'by_kind_diagnostics' => $byKindDiagnostics
        ];
    }

    private function classifyReferencedTopicsByCacheStatus(array $topics, array $runtimeCache, array $sessionState): array
    {
        $currentTopics = [];
        $staleTopics = [];
        $missingTopics = [];

        foreach ($topics as $topic) {
            $record = $runtimeCache[$topic] ?? null;
            if (!is_array($record)) {
                $missingTopics[] = $topic;
                continue;
            }

            if ($this->isRecordCurrentSession($record, $sessionState)) {
                $currentTopics[] = $topic;
                continue;
            }

            $staleTopics[] = $topic;
        }

        sort($currentTopics, SORT_STRING);
        sort($staleTopics, SORT_STRING);
        sort($missingTopics, SORT_STRING);

        return [
            'current' => $currentTopics,
            'stale' => $staleTopics,
            'missing' => $missingTopics
        ];
    }

    private function buildTopicPreview(array $topics): string
    {
        if ($topics === []) {
            return '-';
        }

        $preview = implode(' | ', array_slice($topics, 0, self::DIAGNOSTIC_PREVIEW_LIMIT));
        if (count($topics) > self::DIAGNOSTIC_PREVIEW_LIMIT) {
            $preview .= ' | ...';
        }

        return $preview;
    }

    private function buildCombinedTopicIssuePreview(array $missingTopics, array $staleTopics): string
    {
        $issues = [];
        foreach ($missingTopics as $topic) {
            $issues[] = $this->Translate('missing:') . $topic;
        }
        foreach ($staleTopics as $topic) {
            $issues[] = $this->Translate('stale:') . $topic;
        }

        return $this->buildTopicPreview($issues);
    }

    private function parseBundleTimestamp(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return 0;
            }

            if (ctype_digit($trimmed)) {
                return max(0, (int)$trimmed);
            }

            $timestamp = strtotime($trimmed);
            if ($timestamp !== false) {
                return $timestamp;
            }
        }

        return 0;
    }

    private function buildBundleSessionState(array $bundle, array $state): array
    {
        $bundleSession = is_array($bundle['session'] ?? null) ? $bundle['session'] : [];
        $sessionId = trim((string)($bundleSession['id'] ?? $state['session_id'] ?? ''));
        $startedAt = $this->parseBundleTimestamp($bundleSession['started_at'] ?? ($state['session_started_at'] ?? null));

        return [
            'id' => $sessionId,
            'started_at' => $startedAt,
            'parent_id' => 0,
            'active' => $sessionId !== '' || $startedAt > 0,
            'sequence' => 1
        ];
    }

    private function refreshMqttSessionState(): void
    {
        $this->logPerformanceMarker(__FUNCTION__, 'start');
        if ($this->isBundleMode()) {
            $this->logPerformanceMarker(__FUNCTION__, 'bundle_mode_skip');
            return;
        }

        if ($this->hasCompatibleActiveParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            $state = $this->readMqttSessionState();
            $currentParentId = $this->getCurrentParentId();
            if (!($state['active'] ?? false) || (int)($state['parent_id'] ?? 0) !== $currentParentId || trim((string)($state['id'] ?? '')) === '') {
                $this->startNewMqttSession();
            }
            $this->logPerformanceMarker(__FUNCTION__, 'active_parent');
            return;
        }

        $this->markMqttSessionInactive();
        $this->logPerformanceMarker(__FUNCTION__, 'inactive_parent');
    }

    private function startNewMqttSession(): void
    {
        if (!$this->hasCompatibleParentModule(HAIds::MODULE_MQTT_CLIENT)) {
            return;
        }

        $state = $this->readMqttSessionState();
        $sequence = max(0, (int)($state['sequence'] ?? 0)) + 1;
        $startedAt = time();
        $newState = [
            'id' => $this->getCurrentParentId() . '-' . $sequence . '-' . $startedAt,
            'started_at' => $startedAt,
            'parent_id' => $this->getCurrentParentId(),
            'active' => true,
            'sequence' => $sequence
        ];

        $this->writeMqttSessionState($newState);
    }

    private function markMqttSessionInactive(): void
    {
        $state = $this->readMqttSessionState();
        if (!($state['active'] ?? false) && (int)($state['parent_id'] ?? 0) === $this->getCurrentParentId()) {
            return;
        }

        $state['active'] = false;
        $state['parent_id'] = $this->getCurrentParentId();
        $this->writeMqttSessionState($state);
    }

    private function readMqttSessionState(): array
    {
        $decoded = $this->readJsonAttributeArraySafe(self::ATTRIBUTE_MQTT_SESSION_STATE);

        return [
            'id' => trim((string)($decoded['id'] ?? '')),
            'started_at' => max(0, (int)($decoded['started_at'] ?? 0)),
            'parent_id' => max(0, (int)($decoded['parent_id'] ?? 0)),
            'active' => (bool)($decoded['active'] ?? false),
            'sequence' => max(0, (int)($decoded['sequence'] ?? 0))
        ];
    }

    private function writeMqttSessionState(array $state): void
    {
        $this->WriteAttributeString(
            self::ATTRIBUTE_MQTT_SESSION_STATE,
            json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    private function readJsonAttributeArraySafe(string $attribute): array
    {
        try {
            $raw = $this->ReadAttributeString($attribute);
        } catch (Throwable $e) {
            $this->debugExpert(__FUNCTION__, 'Attribute konnte nicht gelesen werden.', [
                'Attribute' => $attribute,
                'Error' => $e->getMessage()
            ], true);
            return [];
        }

        if (trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->debugExpert(__FUNCTION__, 'Attribute enthält kein gültiges JSON.', [
                'Attribute' => $attribute,
                'Error' => $e->getMessage()
            ], true);
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function isRecordCurrentSession(array $record, ?array $sessionState = null): bool
    {
        $sessionState ??= $this->readMqttSessionState();
        if (!($sessionState['active'] ?? false)) {
            return false;
        }

        $sessionId = trim((string)($sessionState['id'] ?? ''));
        if ($sessionId !== '') {
            $recordSessionId = trim((string)($record['session_id'] ?? ''));
            if ($recordSessionId !== '') {
                return $recordSessionId === $sessionId;
            }
        }

        $startedAt = max(0, (int)($sessionState['started_at'] ?? 0));
        $receivedAt = max(0, (int)($record['received_at'] ?? 0));
        return $startedAt > 0 && $receivedAt >= $startedAt;
    }

    private function buildSessionCaption(): string
    {
        $state = $this->readMqttSessionState();
        $startedAt = (int)($state['started_at'] ?? 0);
        $sessionId = trim((string)($state['id'] ?? ''));
        $sessionSuffix = ' | ID ' . ($sessionId !== '' ? $sessionId : '-');
        if ($startedAt <= 0) {
            return $this->Translate('no active session') . $sessionSuffix;
        }

        $timeText = date('Y-m-d H:i:s', $startedAt);
        if ($state['active'] ?? false) {
            return sprintf($this->Translate('active since %s'), $timeText) . $sessionSuffix;
        }

        return sprintf($this->Translate('inactive | last session %s'), $timeText) . $sessionSuffix;
    }

    private function buildExportSessionInfo(): array
    {
        $state = $this->readMqttSessionState();
        return [
            'id' => $state['id'],
            'active' => (bool)$state['active'],
            'started_at' => $state['started_at'] > 0 ? date(DATE_ATOM, (int)$state['started_at']) : null,
            'parent_id' => (int)$state['parent_id']
        ];
    }

    private function collectTopicsFromDecodedPayload(mixed $value, array &$topics, ?string $baseTopic = null, array $path = []): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $nestedValue) {
                $nestedPath = $path;
                if (is_string($key)) {
                    $nestedPath[] = $key;
                }
                $this->collectTopicsFromDecodedPayload($nestedValue, $topics, $baseTopic, $nestedPath);
            }
            return;
        }

        if (!is_string($value)) {
            return;
        }

        $currentKey = $path[count($path) - 1] ?? null;
        if (!is_string($currentKey) || !$this->isReferencedRuntimeTopicKey($currentKey)) {
            return;
        }

        $topic = $this->resolveRelativeTopicReference($value, $baseTopic);
        if ($topic === null) {
            return;
        }

        $this->addReferencedTopic($topics, $topic, $this->determineReferencedRuntimeTopicKind($currentKey));
    }

    private function isReferencedRuntimeTopicKey(string $currentKey): bool
    {
        return str_ends_with($currentKey, '_topic') || preg_match('/_t$/', $currentKey) === 1;
    }

    private function determineReferencedRuntimeTopicKind(string $currentKey): string
    {
        // Befehls-Topics enden in Lang- und Kurzform gleich (mode_command_topic / mode_cmd_t, pow_cmd_t, …);
        // als state gezählt erschienen sie in der Bundle-Diagnose als „fehlende Zustandsmeldung“. Zwei
        // Befehls-Topics heißen in HA anders (abbreviations.py): set_position_topic und set_fan_speed_topic.
        if (str_ends_with($currentKey, 'command_topic') || str_ends_with($currentKey, 'cmd_t')
            || in_array($currentKey, ['set_position_topic', 'set_pos_t', 'set_fan_speed_topic', 'set_fan_spd_t'], true)) {
            return 'command';
        }

        /** @noinspection SpellCheckingInspection */
        return match ($currentKey) {
            'availability_topic', 'avty_t' => 'availability',
            'json_attributes_topic', 'json_attr_t' => 'attributes',
            default => 'state'
        };
    }

    private function addReferencedTopic(array &$topics, string $topic, string $kind): void
    {
        $topic = trim($topic, '/');
        if ($topic === '') {
            return;
        }

        if (!isset($topics[$topic]) || !is_array($topics[$topic])) {
            $topics[$topic] = [];
        }

        $topics[$topic][$kind] = true;
    }

    private function normalizeRelativeTopicBase(mixed $value): ?string
    {
        $baseTopic = trim((string)$value, '/');
        return $baseTopic === '' ? null : $baseTopic;
    }

    private function resolveRelativeTopicReference(mixed $value, ?string $baseTopic): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $topic = trim($value);
        if ($topic === '') {
            return null;
        }

        if (!str_starts_with($topic, '~/')) {
            return trim($topic, '/');
        }

        $baseTopic = $this->normalizeRelativeTopicBase($baseTopic);
        if ($baseTopic === null) {
            return trim($topic, '/');
        }

        return $baseTopic . substr($topic, 1);
    }
}

