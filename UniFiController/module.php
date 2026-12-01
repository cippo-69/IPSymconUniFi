<?php

declare(strict_types=1);

/**
 * UniFiController – Anbindung des UniFi Network Controllers an IP-Symcon.
 *
 * Funktionen:
 *  - LEDs aller Geräte standortweit ein/aus (Einstellung „Device LEDs“ des Standorts)
 *  - LED-Übersteuerung je Gerät: Standard (folgt Standort) / Ein / Aus
 *  - Online-Status je Gerät
 *  - optional: standortweite LEDs nach x Minuten automatisch wieder aus
 *  - Display-Helligkeit (Geräte mit Display)
 *  - HTML-Kachel (Kachel-Visualisierung): Controller, Geräte, Ports, PoE, Clients, Alarme,
 *    Bedienung LED, Display und „Gerät suchen“; Farben aus dem Modul „Visu Design“
 *
 * Unterstützt den selbst gehosteten Controller (UniFi Network Application, z. B. Docker)
 * und UniFi-OS-Konsolen (UDM, UCG, Cloud Key Gen2+, UniFi OS Server).
 */
class UniFiController extends IPSModule
{
    private const PROFILE_LED = 'UNIFI.LEDMode';
    private const LED_MODES = [0 => 'default', 1 => 'on', 2 => 'off'];

    // Eigene Statuscodes (siehe form.json)
    private const STATUS_CONFIG = 201;
    private const STATUS_UNREACHABLE = 202;
    private const STATUS_LOGIN = 203;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('TileTitle', 'UniFi Netzwerk'); // Überschrift in der Kachel, leer = keine

        $this->RegisterPropertyBoolean('Active', false);
        $this->RegisterPropertyInteger('ControllerType', 0); // 0 = Network Application, 1 = UniFi OS
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 8443);
        $this->RegisterPropertyString('Site', 'default');
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyBoolean('VerifySSL', false);
        $this->RegisterPropertyInteger('UpdateInterval', 300);
        $this->RegisterPropertyBoolean('DeviceVariables', true);
        $this->RegisterPropertyInteger('AutoOffMinutes', 0);

        $this->RegisterAttributeString('Cookie', '');
        $this->RegisterAttributeString('CsrfToken', '');
        $this->RegisterAttributeString('Devices', '{}');
        $this->RegisterAttributeString('LastError', '');
        $this->RegisterAttributeString('Tile', '{}');
        $this->RegisterAttributeString('Action', '{}');

        $this->RegisterTimer('UpdateTimer', 0, 'UNIFI_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('AutoOffTimer', 0, 'UNIFI_AutoOff($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->WatchDesign();

        if (!IPS_VariableProfileExists(self::PROFILE_LED)) {
            IPS_CreateVariableProfile(self::PROFILE_LED, VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon(self::PROFILE_LED, 'Bulb');
            IPS_SetVariableProfileAssociation(self::PROFILE_LED, 0, 'Standard (Standort)', '', -1);
            IPS_SetVariableProfileAssociation(self::PROFILE_LED, 1, 'Ein', '', 0x00C000);
            IPS_SetVariableProfileAssociation(self::PROFILE_LED, 2, 'Aus', '', 0x808080);
        }

        $this->RegisterVariableBoolean('SiteLEDs', 'LEDs Standort', '~Switch', 10);
        $this->EnableAction('SiteLEDs');
        $this->RegisterVariableInteger('LastUpdate', 'Letzte Aktualisierung', '~UnixTimestamp', 20);

        // Sitzung verwerfen, Zugangsdaten können sich geändert haben
        $this->WriteAttributeString('Cookie', '');
        $this->WriteAttributeString('CsrfToken', '');

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetTimerInterval('AutoOffTimer', 0);
            $this->SetStatus(IS_INACTIVE);
            $this->Push();
            return;
        }
        if ($this->ReadPropertyString('Host') === '' || $this->ReadPropertyString('Username') === ''
            || $this->ReadPropertyString('Password') === '') {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(self::STATUS_CONFIG);
            $this->Push();
            return;
        }

        $interval = max(0, $this->ReadPropertyInteger('UpdateInterval'));
        $this->SetTimerInterval('UpdateTimer', $interval > 0 ? max(30, $interval) * 1000 : 0);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Update();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IM_CHANGESETTINGS) { // Theme-Wechsel in „Visu Design“
            $this->Push();
            return;
        }
        if ($Message === IPS_KERNELSTARTED && $this->ReadPropertyBoolean('Active')) {
            $this->Update();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if (strpos($Ident, 'Tile') === 0) {
            $this->TileAction($Ident, (string) $Value);
            return;
        }
        if ($Ident === 'SiteLEDs') {
            $this->SetSiteLEDs((bool) $Value);
            $this->Update();
            return;
        }
        if (strpos($Ident, 'LED_') === 0) {
            $mac = $this->MacFromHex(substr($Ident, 4));
            $mode = self::LED_MODES[(int) $Value] ?? null;
            if ($mode === null) {
                throw new Exception('Ungültiger LED-Modus: ' . $Value);
            }
            $this->SetDeviceLED($mac, $mode);
            $this->Update();
            return;
        }
        if (strpos($Ident, 'LCM_') === 0) {
            $this->SetDisplayBrightness($this->MacFromHex(substr($Ident, 4)), (int) $Value);
            $this->Update();
            return;
        }
        throw new Exception('Unbekannter Ident: ' . $Ident);
    }

    // ---------------------------------------------------------------------
    // Öffentliche Funktionen (UNIFI_…)
    // ---------------------------------------------------------------------

    /** Liest Standort-LED-Einstellung und Geräteliste und aktualisiert die Variablen. */
    public function Update(): bool
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return false;
        }
        $site = $this->SitePath();

        $settings = $this->Api('GET', $site . '/get/setting');
        if ($settings === false) {
            $this->Push();
            return false;
        }
        foreach ($settings as $s) {
            // Fehlt led_enabled, wurde die Einstellung nie geändert: Werkseinstellung ist „LEDs ein“
            if (($s['key'] ?? '') === 'mgmt') {
                $this->SetValue('SiteLEDs', (bool) ($s['led_enabled'] ?? true));
            }
        }

        $devices = $this->Api('GET', $site . '/stat/device');
        if ($devices === false) {
            return false;
        }

        $store = [];
        $pos = 100;
        $withVars = $this->ReadPropertyBoolean('DeviceVariables');
        usort($devices, function ($a, $b) {
            return strcasecmp($a['name'] ?? $a['mac'] ?? '', $b['name'] ?? $b['mac'] ?? '');
        });
        foreach ($devices as $d) {
            if (!isset($d['mac'], $d['_id'])) {
                continue;
            }
            $mac = strtolower($d['mac']);
            $name = $d['name'] ?? ($d['model'] ?? $mac);
            $store[$mac] = ['id' => $d['_id'], 'name' => $name, 'model' => $d['model'] ?? ''];

            if (!$withVars) {
                continue;
            }
            $hex = $this->MacToHex($mac);
            $override = $d['led_override'] ?? 'default';
            $mode = array_search($override, self::LED_MODES, true);

            $this->RegisterVariableInteger('LED_' . $hex, $name . ' LED', self::PROFILE_LED, $pos++);
            $this->EnableAction('LED_' . $hex);
            $this->SetValue('LED_' . $hex, $mode === false ? 0 : $mode);

            $this->RegisterVariableBoolean('ON_' . $hex, $name . ' online', '~Alert.Reversed', $pos++);
            $this->SetValue('ON_' . $hex, (int) ($d['state'] ?? 0) === 1);

            // Geräte mit Display (z. B. USW Gen2): Helligkeit 0–100 %
            if (array_key_exists('lcm_brightness', $d)) {
                $this->RegisterVariableInteger('LCM_' . $hex, $name . ' Display', '~Intensity.100', $pos++);
                $this->EnableAction('LCM_' . $hex);
                $this->SetValue('LCM_' . $hex, (int) $d['lcm_brightness']);
            }
        }
        $this->WriteAttributeString('Devices', json_encode($store));
        $this->SetValue('LastUpdate', time());
        $this->SetStatus(IS_ACTIVE);

        // Zusatzdaten für die Kachel; Fehler hier machen die Aktualisierung nicht ungültig
        $sysinfo = $this->Api('GET', $site . '/stat/sysinfo') ?: [];
        $health = $this->Api('GET', $site . '/stat/health') ?: [];
        // Alarme: Pfad je nach Controller-Version verschieden; null = nicht abrufbar
        $alarms = null;
        foreach (['/stat/alarm?archived=false', '/list/alarm'] as $ap) {
            $r = $this->Api('GET', $site . $ap, null, true, true);
            if ($r !== false) {
                $alarms = $r;
                break;
            }
        }
        $this->WriteAttributeString('Tile', json_encode($this->TileData($devices, $sysinfo[0] ?? [], $health, $alarms)));
        $this->Push();
        return true;
    }

    /** LEDs aller Geräte standortweit ein- (true) oder ausschalten (false). */
    public function SetSiteLEDs(bool $Enabled): bool
    {
        $result = $this->Api('POST', $this->SitePath() . '/set/setting/mgmt', ['led_enabled' => $Enabled]);
        if ($result === false) {
            return false;
        }
        $this->SetValue('SiteLEDs', $Enabled);

        $minutes = $this->ReadPropertyInteger('AutoOffMinutes');
        $this->SetTimerInterval('AutoOffTimer', ($Enabled && $minutes > 0) ? $minutes * 60 * 1000 : 0);
        return true;
    }

    /** LED-Übersteuerung eines Geräts: 'default' (folgt Standort), 'on' oder 'off'. */
    public function SetDeviceLED(string $MAC, string $Mode): bool
    {
        $Mode = strtolower($Mode);
        if (!in_array($Mode, self::LED_MODES, true)) {
            throw new Exception('Modus muss default, on oder off sein');
        }
        $mac = strtolower($MAC);
        $id = $this->DeviceId($mac);
        if ($id === null) {
            $this->LogMessage('UniFi: Gerät ' . $mac . ' nicht gefunden', KL_WARNING);
            return false;
        }
        $result = $this->Api('PUT', $this->SitePath() . '/rest/device/' . rawurlencode($id), ['led_override' => $Mode]);
        if ($result === false) {
            return false;
        }
        $ident = 'LED_' . $this->MacToHex($mac);
        if (@$this->GetIDForIdent($ident)) {
            $this->SetValue($ident, array_search($Mode, self::LED_MODES, true));
        }
        return true;
    }

    /** Display-Helligkeit eines Geräts mit Display in % (1–100, der Controller lässt 0 nicht zu). */
    public function SetDisplayBrightness(string $MAC, int $Percent): bool
    {
        $mac = strtolower($MAC);
        $id = $this->DeviceId($mac);
        if ($id === null) {
            $this->LogMessage('UniFi: Gerät ' . $mac . ' nicht gefunden', KL_WARNING);
            return false;
        }
        $Percent = max(1, min(100, $Percent)); // Controller erlaubt 1–100 %
        $result = $this->Api('PUT', $this->SitePath() . '/rest/device/' . rawurlencode($id), [
            'lcm_brightness_override' => true,
            'lcm_brightness'          => $Percent
        ]);
        if ($result === false) {
            return false;
        }
        $ident = 'LCM_' . $this->MacToHex($mac);
        if (@$this->GetIDForIdent($ident)) {
            $this->SetValue($ident, $Percent);
        }
        return true;
    }

    /** Setzt die LED-Übersteuerung aller Geräte (z. B. 'default', um Einzelübersteuerungen aufzuheben). */
    public function SetAllDeviceLEDs(string $Mode): bool
    {
        $devices = json_decode($this->ReadAttributeString('Devices'), true) ?: [];
        if (count($devices) === 0 && $this->Update()) {
            $devices = json_decode($this->ReadAttributeString('Devices'), true) ?: [];
        }
        $ok = true;
        foreach (array_keys($devices) as $mac) {
            $ok = $this->SetDeviceLED((string) $mac, $Mode) && $ok;
        }
        return $ok;
    }

    /** Diagnose: GET auf einen Pfad unterhalb von /api/s/<site> (z. B. '/stat/health'), Antwort als JSON. */
    public function ApiRaw(string $Path): string
    {
        $r = $this->Api('GET', $this->SitePath() . '/' . ltrim($Path, '/'));
        return $r === false ? 'Fehler: ' . $this->ReadAttributeString('LastError') : json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /** Letzte Fehlermeldung des Controllers. */
    public function GetLastError(): string
    {
        return $this->ReadAttributeString('LastError');
    }

    /** Diagnose: LED-relevante Felder aus Standort-Einstellung und Geräten als JSON. */
    public function DiagnoseLED(): string
    {
        $out = ['mgmt' => null, 'devices' => []];
        $site = $this->SitePath();
        foreach ($this->Api('GET', $site . '/get/setting') ?: [] as $s) {
            if (($s['key'] ?? '') === 'mgmt') {
                $out['mgmt'] = array_filter($s, function ($k) {
                    return stripos($k, 'led') !== false || $k === '_id';
                }, ARRAY_FILTER_USE_KEY);
            }
        }
        foreach ($this->Api('GET', $site . '/stat/device') ?: [] as $d) {
            $out['devices'][] = array_filter($d, function ($k) {
                return stripos($k, 'led') !== false || stripos($k, 'lcm') !== false || stripos($k, 'display') !== false || stripos($k, 'night') !== false || in_array($k, ['name', 'model', 'version', 'state', 'cfgversion', 'provisioned_at', 'config_network', 'last_seen'], true);
            }, ARRAY_FILTER_USE_KEY);
        }
        return json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /** Vom Timer aufgerufen: schaltet die Standort-LEDs nach Ablauf wieder aus. */
    public function AutoOff(): void
    {
        $this->SetTimerInterval('AutoOffTimer', 0);
        $this->SetSiteLEDs(false);
    }


    /** „Gerät suchen“: Gerät blinkt (true) bzw. hört auf zu blinken (false). */
    public function Locate(string $MAC, bool $On): bool
    {
        $mac = strtolower($MAC);
        $result = $this->Api('POST', $this->SitePath() . '/cmd/devmgr', ['cmd' => $On ? 'set-locate' : 'unset-locate', 'mac' => $mac]);
        return $result !== false;
    }

    // ---------------------------------------------------------------------
    // Kachel (HTML-SDK)
    // ---------------------------------------------------------------------

    public function GetVisualizationTile()
    {
        $initial = '<script>handleMessage(' . json_encode(json_encode((['title' => $this->ReadPropertyString('TileTitle')] + $this->BuildState()))) . ');</script>';
        return $this->DesignStyle() . file_get_contents(__DIR__ . '/module.html') . $this->DesignScript() . $initial;
    }

    private function TileAction(string $ident, string $value): void
    {
        $v = json_decode($value, true);
        $mac = is_array($v) ? (string) ($v['mac'] ?? '') : '';
        switch ($ident) {
            case 'TileRefresh':
                $ok = $this->Update();
                $this->Act('Aktualisieren', $ok);
                return;
            case 'TileSiteLED':
                $ok = $this->SetSiteLEDs((bool) $v);
                $this->Act('LEDs Standort ' . ($v ? 'ein' : 'aus'), $ok);
                break;
            case 'TileDevLED':
                $ok = $this->SetDeviceLED($mac, (string) ($v['mode'] ?? 'default'));
                $this->Act('LED ' . $this->DevName($mac), $ok);
                break;
            case 'TileLCM':
                $ok = $this->SetDisplayBrightness($mac, (int) ($v['value'] ?? 50));
                $this->Act('Display ' . $this->DevName($mac), $ok);
                break;
            case 'TileLocate':
                $ok = $this->Locate($mac, (bool) ($v['on'] ?? false));
                $this->Act('Suchen ' . $this->DevName($mac), $ok);
                break;
            case 'TileDismiss':
                $this->WriteAttributeString('Action', '{}');
                $this->Push();
                return;
            default:
                throw new Exception('Unbekannte Kachel-Aktion: ' . $ident);
        }
        IPS_Sleep(1000); // Controller übernimmt die Änderung, danach Stand neu lesen
        $this->Update();
    }

    private function Act(string $name, bool $ok): void
    {
        $this->WriteAttributeString('Action', json_encode([
            'name' => $name, 'ts' => time(), 'ok' => $ok, 'msg' => $ok ? '' : $this->ReadAttributeString('LastError')
        ]));
        $this->Push();
    }

    private function DevName(string $mac): string
    {
        $devices = json_decode($this->ReadAttributeString('Devices'), true) ?: [];
        return $devices[strtolower($mac)]['name'] ?? $mac;
    }

    /** Verdichtet die Controller-Antworten auf die Felder, die die Kachel anzeigt. */
    private function TileData(array $devices, array $sysinfo, array $health, ?array $alarms): array
    {
        $num = function ($x) {
            return is_numeric($x) ? (float) $x : null;
        };
        $devs = [];
        foreach ($devices as $d) {
            if (!isset($d['mac'])) {
                continue;
            }
            $ports = [];
            $poeUsed = 0.0;
            $hasPoe = false;
            foreach ($d['port_table'] ?? [] as $p) {
                $poe = !empty($p['poe_enable']) ? $num($p['poe_power'] ?? null) : null;
                if ($poe !== null) {
                    $poeUsed += $poe;
                    $hasPoe = true;
                }
                $ports[] = [
                    'i'    => (int) ($p['port_idx'] ?? 0),
                    'n'    => (string) ($p['name'] ?? ''),
                    'up'   => !empty($p['up']),
                    'sp'   => (int) ($p['speed'] ?? 0),
                    'fd'   => !empty($p['full_duplex']),
                    'poe'  => $poe,
                    'poeC' => !empty($p['poe_caps']) || !empty($p['port_poe']),
                    'err'  => (int) ($p['rx_errors'] ?? 0) + (int) ($p['tx_errors'] ?? 0),
                    'drop' => (int) ($p['rx_dropped'] ?? 0) + (int) ($p['tx_dropped'] ?? 0),
                    'stp'  => (string) ($p['stp_state'] ?? ''),
                    'up_l' => !empty($p['is_uplink']),
                    'sfp'  => !empty($p['sfp_found']) || stripos((string) ($p['media'] ?? ''), 'SFP') !== false,
                    'rx'   => $num($p['rx_bytes-r'] ?? null),
                    'tx'   => $num($p['tx_bytes-r'] ?? null)
                ];
            }
            usort($ports, function ($a, $b) {
                return $a['i'] <=> $b['i'];
            });
            $temp = $num($d['general_temperature'] ?? null);
            if ($temp === null && !empty($d['temperatures'][0]['value'])) {
                $temp = $num($d['temperatures'][0]['value']);
            }
            $up = $d['uplink'] ?? [];
            $devs[] = [
                'mac'     => strtolower($d['mac']),
                'name'    => $d['name'] ?? ($d['model'] ?? $d['mac']),
                'model'   => $d['model'] ?? '',
                'type'    => $d['type'] ?? '',
                'ip'      => $d['ip'] ?? '',
                'fw'      => $d['displayable_version'] ?? ($d['version'] ?? ''),
                'upg'     => !empty($d['upgradable']),
                'upgTo'   => $d['upgrade_to_firmware'] ?? '',
                'state'   => (int) ($d['state'] ?? 0),
                'uptime'  => isset($d['uptime']) ? (int) $d['uptime'] : null,
                'cpu'     => $num($d['system-stats']['cpu'] ?? null),
                'mem'     => $num($d['system-stats']['mem'] ?? null),
                'temp'    => $temp,
                'fan'     => isset($d['fan_level']) ? (int) $d['fan_level'] : null,
                'clients' => isset($d['num_sta']) ? (int) $d['num_sta'] : null,
                'led'     => $d['led_override'] ?? 'default',
                'lcm'     => isset($d['lcm_brightness']) ? (int) $d['lcm_brightness'] : null,
                'locate'  => !empty($d['locating']),
                'poeUsed' => $hasPoe ? round($poeUsed, 1) : null,
                'poeMax'  => $num($d['total_max_power'] ?? null),
                'rx'      => $num($d['rx_bytes-r'] ?? ($up['rx_bytes-r'] ?? null)),
                'tx'      => $num($d['tx_bytes-r'] ?? ($up['tx_bytes-r'] ?? null)),
                'uplink'  => [
                    'type'  => $up['type'] ?? '',
                    'speed' => isset($up['speed']) ? (int) $up['speed'] : null,
                    'port'  => $up['port_idx'] ?? null,
                    'dev'   => $up['uplink_device_name'] ?? ($up['uplink_mac'] ?? '')
                ],
                'ports'   => $ports
            ];
        }
        usort($devs, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        $hl = [];
        foreach ($health as $h) {
            if (!isset($h['subsystem'])) {
                continue;
            }
            $hl[] = [
                'sub'     => $h['subsystem'],
                'status'  => $h['status'] ?? '',
                'user'    => $h['num_user'] ?? null,
                'guest'   => $h['num_guest'] ?? null,
                'iot'     => $h['num_iot'] ?? null,
                'adopted' => $h['num_adopted'] ?? null,
                'pending' => $h['num_pending'] ?? null,
                'disc'    => $h['num_disconnected'] ?? null
            ];
        }

        $al = [];
        foreach ($alarms ?? [] as $a) {
            if (!empty($a['archived'])) {
                continue;
            }
            $al[] = [
                't'   => isset($a['time']) ? (int) floor($a['time'] / 1000) : (isset($a['datetime']) ? strtotime($a['datetime']) : 0),
                'msg' => (string) ($a['msg'] ?? ($a['key'] ?? 'Alarm'))
            ];
        }
        usort($al, function ($a, $b) {
            return $b['t'] <=> $a['t'];
        });

        return [
            'ts'      => time(),
            'ctrl'    => [
                'version' => $sysinfo['version'] ?? '',
                'update'  => !empty($sysinfo['update_available']),
                'name'    => $sysinfo['hostname'] ?? ($sysinfo['name'] ?? '')
            ],
            'siteLed' => $this->GetValue('SiteLEDs'),
            'health'  => $hl,
            'alarmCount' => $alarms === null ? null : count($al),
            'alarms'  => array_slice($al, 0, 10),
            'devices' => $devs
        ];
    }

    private function BuildState(): array
    {
        $tile = json_decode($this->ReadAttributeString('Tile'), true) ?: [];
        $st = IPS_GetInstance($this->InstanceID)['InstanceStatus'];
        $err = '';
        if (!$this->ReadPropertyBoolean('Active')) {
            $err = 'Instanz inaktiv';
        } elseif ($st === self::STATUS_CONFIG) {
            $err = 'Konfiguration unvollständig (Host, Benutzer, Kennwort)';
        } elseif ($tile === []) {
            $err = 'Noch keine Daten vom Controller';
        }
        return [
            'error'  => $err,
            'status' => $st,
            'now'    => time(),
            'url'    => 'https://' . trim($this->ReadPropertyString('Host')) . ':' . $this->ReadPropertyInteger('Port'),
            'autoOff' => $this->ReadPropertyInteger('AutoOffMinutes'),
            'action' => json_decode($this->ReadAttributeString('Action'), true) ?: null,
            't'      => $tile
        ];
    }

    private function Push(): void
    {
        $this->UpdateVisualizationValue(json_encode(['design' => $this->DesignCSS()] + (['title' => $this->ReadPropertyString('TileTitle')] + $this->BuildState())));
    }

    /**
     * Farben und Layout aus dem Modul „Visu Design“ (W5D, ab 1.5); module.html hat kein eigenes CSS.
     * Das CSS kommt zusätzlich mit jedem Zustand mit (Feld design), damit ein Theme-Wechsel ankommt.
     */
    private function DesignStyle(): string
    {
        return '<style id="w5d">' . $this->DesignCSS() . '</style>';
    }

    private function DesignID(): int
    {
        $guid = '{018EEC85-8FFC-4E1F-A966-702C4BBDC2E8}';
        if (!IPS_ModuleExists($guid)) {
            return 0;
        }
        $ids = IPS_GetInstanceListByModuleID($guid);
        sort($ids);
        return $ids[0] ?? 0;
    }

    private function DesignCSS(): string
    {
        $id = $this->DesignID();
        if ($id <= 0 || !function_exists('W5D_GetCSS')) {
            return '';
        }
        return W5D_GetCSS($id) . (function_exists('W5D_GetTileCSS') ? W5D_GetTileCSS($id) : '');
    }

    private function DesignScript(): string
    {
        $id = $this->DesignID();
        return $id > 0 && function_exists('W5D_GetTileJS') ? '<script>' . W5D_GetTileJS($id) . '</script>' : '';
    }

    private function WatchDesign(): void
    {
        $id = $this->DesignID();
        if ($id > 0) {
            $this->RegisterMessage($id, IM_CHANGESETTINGS);
        }
    }

    // ---------------------------------------------------------------------
    // Controller-Zugriff
    // ---------------------------------------------------------------------

    private function SitePath(): string
    {
        $site = trim($this->ReadPropertyString('Site'));
        return '/api/s/' . rawurlencode($site === '' ? 'default' : $site);
    }

    private function DeviceId(string $mac): ?string
    {
        $devices = json_decode($this->ReadAttributeString('Devices'), true) ?: [];
        if (!isset($devices[$mac]) && $this->Update()) {
            $devices = json_decode($this->ReadAttributeString('Devices'), true) ?: [];
        }
        return $devices[$mac]['id'] ?? null;
    }

    /** @return array|false Inhalt von "data" oder false bei Fehler */
    private function Api(string $method, string $path, ?array $body = null, bool $retry = true, bool $quiet = false)
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return false;
        }
        if ($this->ReadAttributeString('Cookie') === '' && !$this->Login()) {
            return false;
        }
        $prefix = $this->ReadPropertyInteger('ControllerType') === 1 ? '/proxy/network' : '';
        $res = $this->Http($method, $prefix . $path, $body, true);

        if (isset($res['headers']['x-updated-csrf-token'][0])) {
            $this->WriteAttributeString('CsrfToken', $res['headers']['x-updated-csrf-token'][0]);
        }
        if ($res['code'] === 0) {
            $this->WriteAttributeString('LastError', $method . ' ' . $path . ' → keine Antwort vom Controller');
            $this->SetStatus(self::STATUS_UNREACHABLE);
            return false;
        }

        $json = json_decode($res['body'], true);
        $loginRequired = in_array($res['code'], [401, 403], true)
            || (($json['meta']['msg'] ?? '') === 'api.err.LoginRequired');
        if ($loginRequired) {
            $this->WriteAttributeString('Cookie', '');
            if ($retry) {
                return $this->Api($method, $path, $body, false, $quiet);
            }
            $this->SetStatus(self::STATUS_LOGIN);
            return false;
        }
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($json)) {
            if ($quiet) {
                return false;
            }
            $this->WriteAttributeString('LastError', sprintf('%s %s → HTTP %d %s', $method, $path, $res['code'], substr($res['body'], 0, 300)));
            $this->LogMessage('UniFi: ' . $this->ReadAttributeString('LastError'), KL_WARNING);
            return false;
        }
        if (isset($json['meta']['rc']) && $json['meta']['rc'] !== 'ok') {
            if ($quiet) {
                return false;
            }
            $this->WriteAttributeString('LastError', sprintf('%s %s → %s', $method, $path, $json['meta']['msg'] ?? 'Fehler'));
            $this->LogMessage('UniFi: ' . $this->ReadAttributeString('LastError'), KL_WARNING);
            return false;
        }
        return $json['data'] ?? [];
    }

    private function Login(): bool
    {
        $isOS = $this->ReadPropertyInteger('ControllerType') === 1;
        $res = $this->Http('POST', $isOS ? '/api/auth/login' : '/api/login', [
            'username' => $this->ReadPropertyString('Username'),
            'password' => $this->ReadPropertyString('Password'),
            'remember' => true
        ], false);

        if ($res['code'] === 0) {
            $this->SetStatus(self::STATUS_UNREACHABLE);
            return false;
        }
        if ($res['code'] !== 200) {
            $this->SendDebug('Login', 'HTTP ' . $res['code'], 0);
            $this->SetStatus(self::STATUS_LOGIN);
            return false;
        }

        $cookies = [];
        foreach ($res['headers']['set-cookie'] ?? [] as $line) {
            $pair = trim(explode(';', $line, 2)[0]);
            if ($pair !== '' && strpos($pair, '=') !== false) {
                $cookies[strstr($pair, '=', true)] = $pair;
            }
        }
        if (count($cookies) === 0) {
            $this->SetStatus(self::STATUS_LOGIN);
            return false;
        }
        $this->WriteAttributeString('Cookie', implode('; ', $cookies));
        // UniFi OS liefert den Token im Header, die Network Application als Cookie csrf_token
        $csrf = $res['headers']['x-csrf-token'][0] ?? ($res['headers']['x-updated-csrf-token'][0] ?? '');
        if ($csrf === '' && isset($cookies['csrf_token'])) {
            $csrf = substr($cookies['csrf_token'], strlen('csrf_token='));
        }
        $this->WriteAttributeString('CsrfToken', $csrf);
        $this->SendDebug('Login', 'OK, Cookies: ' . implode(', ', array_keys($cookies)), 0);
        return true;
    }

    /** @return array{code:int, body:string, headers:array} */
    private function Http(string $method, string $path, ?array $body, bool $auth): array
    {
        $url = 'https://' . trim($this->ReadPropertyString('Host')) . ':' . $this->ReadPropertyInteger('Port') . $path;
        $verify = $this->ReadPropertyBoolean('VerifySSL');

        $headers = ['Accept: application/json'];
        $ch = curl_init($url);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        if ($auth) {
            $headers[] = 'Cookie: ' . $this->ReadAttributeString('Cookie');
            $csrf = $this->ReadAttributeString('CsrfToken');
            if ($csrf !== '') {
                $headers[] = 'X-CSRF-Token: ' . $csrf;
            }
        }

        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $p)))][] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            }
        ]);
        $data = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        // Kennwort nie ins Debug schreiben
        $this->SendDebug('HTTP', $method . ' ' . $path . ' → ' . $code . ($err !== '' ? ' ' . $err : ''), 0);
        if ($data === false) {
            return ['code' => 0, 'body' => '', 'headers' => []];
        }
        return ['code' => $code, 'body' => (string) $data, 'headers' => $respHeaders];
    }

    private function MacToHex(string $mac): string
    {
        return strtoupper(str_replace([':', '-'], '', $mac));
    }

    private function MacFromHex(string $hex): string
    {
        return strtolower(implode(':', str_split($hex, 2)));
    }
}
