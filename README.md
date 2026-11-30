# UniFi für IP-Symcon

Bindet einen UniFi Network Controller an IP-Symcon an. Schwerpunkt ist die LED-Steuerung:
Im Normalbetrieb bleiben die LEDs aller UniFi-Geräte aus und werden bei Bedarf
(Fehlersuche, Gerät suchen) über IPS eingeschaltet.

## Funktionen

| Variable | Bedeutung |
|---|---|
| LEDs Standort | Standortweite Einstellung „Device LEDs“ (Ein/Aus), schaltbar |
| *Gerät* LED | Übersteuerung je Gerät: Standard (folgt Standort) / Ein / Aus, schaltbar |
| *Gerät* online | Verbindungsstatus des Geräts laut Controller |
| *Gerät* Display | Display-Helligkeit 1–100 % (0 lässt der Controller nicht zu) (nur Geräte mit Display, z. B. USW Gen2), schaltbar |
| Letzte Aktualisierung | Zeitpunkt des letzten erfolgreichen Abrufs |

## Kachel (ab 2.0)

Die Instanz ist zugleich eine Kachel für die Kachel-Visualisierung (HTML-SDK). Farben, Layout und Hell/Dunkel
kommen aus dem Modul „Visu Design“ (IPSymconVisuDesign, ab 1.7); die Kachel bringt kein eigenes CSS mit.

| Bereich | Inhalt |
|---|---|
| Kopf | Geräte online, Controller-Version, Clients, offene Alarme (nur wenn der Controller sie über die alte Schnittstelle liefert; Network 10.x nicht), Standort-LEDs |
| Hinweise | Gerät offline, Firmware-Update, Ports mit Fehlern, Störung LAN/WLAN/Internet, Controller-Update, Alarme |
| Standort | Schalter „LEDs aller Geräte“, Zustand der Teilnetze |
| Je Gerät | Status, Modell, IP, CPU, RAM, PoE-Leistung, Laufzeit, Temperatur, Lüfter, Clients, Uplink, Durchsatz, Firmware |
| Ports | Raster aller Ports (Link, Geschwindigkeit, Halbduplex, PoE-Leistung), Liste aktiver Ports mit Fehlerzählern |
| Bedienung | LED Standard/Ein/Aus, Display-Helligkeit, „Gerät suchen“ (blinkt) |
| Alarme | die zehn neuesten offenen Alarme |

Fehlerzähler der Ports zählen seit dem letzten Neustart des Geräts. In der kleinen Kachel sind nur Kopf, Hinweise
und Standort sichtbar. Empfohlene Aktualisierung für die Kachel: 60 s.

Eine Geräteübersteuerung „Ein“ oder „Aus“ hat Vorrang vor der Standorteinstellung. Optional
schaltet die Instanz die Standort-LEDs nach einer einstellbaren Zeit automatisch wieder aus.

## Befehle

```php
UNIFI_Update(int $InstanzID): bool;
UNIFI_SetSiteLEDs(int $InstanzID, bool $Ein): bool;
UNIFI_SetDeviceLED(int $InstanzID, string $MAC, string $Modus): bool; // 'default' | 'on' | 'off'
UNIFI_SetAllDeviceLEDs(int $InstanzID, string $Modus): bool;
UNIFI_SetDisplayBrightness(int $InstanzID, string $MAC, int $Prozent): bool;
UNIFI_DiagnoseLED(int $InstanzID): string;
UNIFI_Locate(int $InstanzID, string $MAC, bool $Ein): bool;
UNIFI_GetLastError(int $InstanzID): string;
```

## Einrichtung

1. Modulverwaltung → `https://github.com/cippo-69/IPSymconUniFi` hinzufügen.
2. Instanz „UniFiController“ anlegen.
3. Controller-Typ wählen: selbst gehostete Network Application (Port 8443, Login `/api/login`)
   oder UniFi OS (Port 443, Login `/api/auth/login`, API unter `/proxy/network`).
4. Eigenes **lokales** Konto im Controller anlegen (Rolle mit Schreibrecht auf Geräte-
   und Standorteinstellungen, ohne Zwei-Faktor-Anmeldung). Ein UI-Cloud-Konto funktioniert nicht.
5. „Verbindung testen und aktualisieren“.

## Hinweise

* Die Schnittstelle ist die inoffizielle Controller-API (`/api/s/<site>/…`). Ubiquiti kann sie mit
  Controller-Updates ändern; nach Updates kurz prüfen.
* Welche LEDs abschalten, hängt vom Gerät ab (Status-LED bzw. LED-Ring immer; Port-LEDs je nach
  Switch-Modell und Firmware). „Gerät suchen“ (Locate) blinkt auch bei abgeschalteten LEDs.
* Das Kennwort wird nicht ins Debug geschrieben.
