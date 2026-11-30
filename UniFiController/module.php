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

        $this->RegisterTimer('UpdateTimer', 0, 'UNIFI_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('AutoOffTimer', 0, 'UNIFI_AutoOff($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);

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
            return;
        }
        if ($this->ReadPropertyString('Host') === '' || $this->ReadPropertyString('Username') === ''
            || $this->ReadPropertyString('Password') === '') {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(self::STATUS_CONFIG);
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
        if ($Message === IPS_KERNELSTARTED && $this->ReadPropertyBoolean('Active')) {
            $this->Update();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'SiteLEDs') {
            $this->SetSiteLEDs((bool) $Value);
            return;
        }
        if (strpos($Ident, 'LED_') === 0) {
            $mac = $this->MacFromHex(substr($Ident, 4));
            $mode = self::LED_MODES[(int) $Value] ?? null;
            if ($mode === null) {
                throw new Exception('Ungültiger LED-Modus: ' . $Value);
            }
            $this->SetDeviceLED($mac, $mode);
            return;
        }
        if (strpos($Ident, 'LCM_') === 0) {
            $this->SetDisplayBrightness($this->MacFromHex(substr($Ident, 4)), (int) $Value);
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
    private function Api(string $method, string $path, ?array $body = null, bool $retry = true)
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
            $this->SetStatus(self::STATUS_UNREACHABLE);
            return false;
        }

        $json = json_decode($res['body'], true);
        $loginRequired = in_array($res['code'], [401, 403], true)
            || (($json['meta']['msg'] ?? '') === 'api.err.LoginRequired');
        if ($loginRequired) {
            $this->WriteAttributeString('Cookie', '');
            if ($retry) {
                return $this->Api($method, $path, $body, false);
            }
            $this->SetStatus(self::STATUS_LOGIN);
            return false;
        }
        if ($res['code'] < 200 || $res['code'] >= 300 || !is_array($json)) {
            $this->WriteAttributeString('LastError', sprintf('%s %s → HTTP %d %s', $method, $path, $res['code'], substr($res['body'], 0, 300)));
            $this->LogMessage('UniFi: ' . $this->ReadAttributeString('LastError'), KL_WARNING);
            return false;
        }
        if (isset($json['meta']['rc']) && $json['meta']['rc'] !== 'ok') {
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
