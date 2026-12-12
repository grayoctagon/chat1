# Chat1

Chat1 ist ein **Proof of Concept (PoC)** für eine PHP-Chat-Anwendung mit mehreren Benutzern. Die Anwendung soll vollständig dateibasiert arbeiten; eine relationale Datenbank ist nicht vorgesehen.

**Stand:** Die Startseite und die Datenstruktur sind vorbereitet. Registrierung, Login, Rechteprüfung und Chat sind noch nicht implementiert. Es gibt keine angelegten Benutzerkonten.

## Geplante Chat-Funktionen

Der Einstieg orientiert sich am vertrauten ChatGPT-Ablauf: Eine Person öffnet einen Chat und spricht direkt mit einem KI-Modell. Das Teilnehmermodell ist nicht auf 1:1 beschränkt. Ein Chat kann beliebig viele menschliche Teilnehmende und mehrere KI-Agenten verbinden (N:M):

- **Direktchat:** Eine Person spricht mit einem KI-Modell.
- **Gruppenchat:** Mehrere Menschen sprechen miteinander, ohne KI.
- **Gemischter Chat:** Mehrere Menschen und ein oder mehrere KI-Agenten sprechen miteinander.
- **Agentenchat:** Mehrere KI-Agenten sprechen miteinander, ohne dass ein Mensch am Gespräch teilnehmen muss.

### Owner, Freigaben und Gäste

Jeder Chat gehört genau einem Plattformkonto (**Owner**) und liegt einmalig in dessen Verzeichnis `data/users/<owner-id>/chats/`. Auch ein reiner Agentenchat hat einen menschlichen Owner mit Plattformkonto. Andere registrierte Benutzer erhalten vom Owner Zugriff auf den bestehenden Chat; es entstehen keine Kopien in ihren Benutzerordnern.

Der Owner kann auch **Gäste ohne Plattformkonto** einladen. Die Einladungs-URL verweist auf einen bestimmten Chat und enthält ein **wiederverwendbares Token**. Damit kann der Gast demselben Chat auch später erneut beitreten, ohne sich zu registrieren. Der Owner legt den Nickname des Gastes fest. Der Link berechtigt nur zum eingeladenen Chat; die Chat-ID allein gewährt keinen Zugriff.

## Projektstruktur

```text
chat1/
├── index.php                       # Bestehende Platzhalter-Startseite
├── README.md
├── LICENSE.txt
├── .gitignore
└── data/                           # Kein Zugriff über HTTP
    ├── .htaccess
    ├── system.json                  # Aktive systemweite Einstellungen (lokal)
    ├── users.json                   # Aktive Kontodaten (lokal)
    ├── system.example.json          # Git-taugliche Standardkonfiguration
    ├── users.example.json           # Git-taugliche leere Kontoliste
    ├── _user-template/              # Kopiervorlage, kein Benutzerkonto
    │   ├── agent-memories.json
    │   ├── notes.json
    │   ├── user-settings.json
    │   └── chats/
    └── users/
        └── <user-id>/               # Erst bei der Kontoanlage erstellt
            ├── agent-memories.json
            ├── notes.json
            ├── user-settings.json
            └── chats/
```

## Datenmodell

- **`system.json`** enthält Projektname, Zeitzone, Schemaversion und die Startwerte für die Benutzer-ID-Vergabe. Keine Zugangsdaten in die Beispielkonfiguration schreiben.
- **`users.json`** enthält die Schemaversion und das Array `users`. Geplante Felder pro Konto: `id` (Hex-String, inklusive eventueller führender Nullen), `username`, `password_hash`, `last_logins` (Array erfolgreicher Anmeldungen) und `last_pw_check` (Zeitpunkt der letzten erfolgreichen Passwortprüfung, bis dahin `null`). Zeitpunkte werden als ISO 8601 in UTC gespeichert. Passwörter werden nie im Klartext gespeichert oder geloggt. Für die spätere Implementierung: `password_hash()` mit `PASSWORD_DEFAULT`, `password_verify()` zur Prüfung und `password_needs_rehash()` für Upgrades.
- **`users/<user-id>/`** trennt Chats, Agentenerinnerungen, Notizen und Einstellungen pro Konto. Der Pfad wird nie aus dem Benutzernamen oder einer ungeprüften Anfrage gebildet. Die spätere Anwendung prüft den Zugriff anhand des angemeldeten Kontos oder, für Gäste, anhand der Berechtigung aus einem gültigen Einladungs-Token. Eine ID allein ist kein Berechtigungsnachweis.
- **ID-Vergabe (geplant):** Mit kryptografisch sicheren Zufallswerten bei vier kleingeschriebenen Hex-Zeichen beginnen. Nach 20 erfolglosen Versuchen die Länge um eins erhöhen und erneut bis zu 20-mal versuchen. Prüfung und Reservierung müssen unter derselben exklusiven Sperre erfolgen, damit parallele Anfragen weder die gleiche ID noch den gleichen Benutzerordner erhalten. Dabei sowohl `users.json` als auch bereits vorhandene Verzeichnisse berücksichtigen.

## Installation

Voraussetzung ist Apache 2.4 mit PHP. Nach einem frischen Checkout die beiden aktiven Dateien aus den Vorlagen anlegen, ohne vorhandene Daten zu ersetzen:

```sh
umask 027
[ -e data/system.json ] || cp data/system.example.json data/system.json
[ -e data/users.json ] || cp data/users.example.json data/users.json
```

`data/.htaccess` enthält `Require all denied`. Damit Apache diese Regel liest, muss für den Datenordner `AllowOverrideList Require` gesetzt sein. Eine direkte Sperre in der Serverkonfiguration schützt den Ordner zusätzlich, falls die `.htaccess` fehlt. Den Beispielpfad an die eigene Installation anpassen:

```apache
<Directory "/pfad/zum/projekt/data">
    Options None
    AllowOverride None
    AllowOverrideList Require
    Require all denied
</Directory>
```

Nach dem Setup prüfen: Die Startseite muss HTTP 200 liefern, während `data/users.json` und `data/system.json` per HTTP nicht abrufbar sein dürfen. Bei einem Reverse Proxy auch über dessen Adresse testen. Liegt ein Git-Checkout im Webroot, müssen `.git/` und lokale Betriebsnotizen ebenfalls für HTTP gesperrt sein. Der Apache-Benutzer braucht für den aktuellen Stand keine Schreibrechte im Datenordner. Die `.gitignore` hält Laufzeitdaten, Benutzerordner und lokale Betriebsnotizen aus Git heraus; sie schützt diese Dateien nicht vor HTTP-Zugriff.

## Was vor einem Produktiveinsatz anders gelöst werden sollte

- **Daten außerhalb des Webroots:** Nicht allein auf `.htaccess` und korrekte Proxy-Regeln verlassen. Den Datenordner außerhalb der öffentlich ausgelieferten Pfade ablegen und App-Prozesse mit eigenen, minimalen Dateirechten betreiben.
- **Dateizugriffe und Skalierung:** `users.json` ist ein gemeinsamer Engpass. Für zuverlässige Schreibzugriffe sind eine stabile Sperrdatei, atomarer Austausch im selben Dateisystem und Wiederherstellung nach Teilfehlern nötig. Mehrere Server brauchen zusätzlich eine abgestimmte Speicherstrategie.
- **Kurze IDs und Benutzertrennung:** Vier Hex-Zeichen sind leicht aufzuzählen. Für öffentlich sichtbare IDs längere Zufallswerte verwenden und in jedem Fall jeden Zugriff pro Konto autorisieren.
- **Anmeldung und Browser-Sicherheit:** Sichere Session-Cookies, CSRF-Schutz, Schutz gegen Brute Force, Eingabeprüfung und kontextgerechtes HTML-Escaping implementieren und testen. Diese Funktionen sind im Grundgerüst nicht vorhanden.
- **Datenschutz und Betrieb:** Anmeldehistorie begrenzen, Lösch- und Aufbewahrungsregeln definieren, Backup und Wiederherstellung testen. Zugangsdaten gehören weder in Git noch in Protokolle oder Beispieldateien.

Die folgenden zwei Abschnitte und die Lizenzdatei stammen aus der [ESP32-ESPNow-Remote-Controller-Vorlage](https://github.com/grayoctagon/ESP32-ESPNow-Remote-Controller/blob/0e8d49b3da60c36e6b775c54839cdd132d4e7ccf/README.md).

## AI Disclaimer

Dieses Projekt entsteht in einem iterativen, menschlich gesteuerten Entwicklungsprozess unter Einsatz generativer KI. Es beinhaltet wesentliche menschliche geistige und schöpferische Beiträge, insbesondere bei der Definition der Anforderungen, der Gestaltung der Softwarearchitektur und Projektstruktur sowie der Festlegung der Implementierungslogik. Generative KI dient dabei als unterstützendes Entwicklungswerkzeug.

Das Projekt steht unter der Lizenz Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0). Die Lizenzierung und die Urheberrechtsangaben beziehen sich auf die schutzfähigen Bestandteile sowie die schöpferische Gesamtgestaltung des Projekts, soweit entsprechende Rechte bestehen.

Die Software kann Fehler oder Sicherheitslücken enthalten. Es gelten die Gewährleistungs- und Haftungsregelungen der Lizenz.

## Lizenz

Lizenziert unter **CC-BY-SA 4.0**.
Attribution-ShareAlike 4.0 International CC-BY-SA 

Die Inhalte dürfen unter **Angabe der Quelle** https://github.com/grayoctagon/ verwendet, geteilt und bearbeitet werden. Bearbeitete Versionen müssen unter denselben Lizenzbedingungen veröffentlicht werden.



(details see [LICENSE.txt](LICENSE.txt) file)

[![CC-BY-SA](https://i.creativecommons.org/l/by-sa/4.0/88x31.png)](#license)
