# Chat1

Chat1 ist ein **Proof of Concept (PoC)** für eine PHP-Chat-Anwendung mit mehreren Benutzern. Die Anwendung soll vollständig dateibasiert arbeiten; eine relationale Datenbank ist nicht vorgesehen.

**Stand:** Die Startseite und die Datenstruktur sind vorbereitet. Registrierung, Login, Rechteprüfung und Chat sind noch nicht implementiert. Es gibt keine angelegten Benutzerkonten.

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
- **`users/<user-id>/`** trennt Chats, Agentenerinnerungen, Notizen und Einstellungen pro Konto. Der Pfad wird nie aus dem Benutzernamen oder einer ungeprüften Anfrage gebildet. Die spätere Anwendung muss den Zugriff anhand des angemeldeten Kontos prüfen; eine ID ist kein Geheimnis und kein Berechtigungsnachweis.
- **ID-Vergabe (geplant):** Mit kryptografisch sicheren Zufallswerten bei vier kleingeschriebenen Hex-Zeichen beginnen. Nach 20 erfolglosen Versuchen die Länge um eins erhöhen und erneut bis zu 20-mal versuchen. Prüfung und Reservierung müssen unter derselben exklusiven Sperre erfolgen, damit parallele Anfragen weder die gleiche ID noch den gleichen Benutzerordner erhalten. Dabei sowohl `users.json` als auch bereits vorhandene Verzeichnisse berücksichtigen.

## Lokaler Betrieb

Voraussetzung ist Apache 2.4 mit PHP. In dieser Installation lauscht Apache auf `127.0.0.1:8081`; nginx reicht `/a/chat1/` an Apache unter `/chat1/` weiter. Die öffentliche Testadresse ist [home2.8th.at/ai/a/chat1/](https://home2.8th.at/ai/a/chat1/).

Nach einem frischen Checkout die beiden aktiven Dateien aus den Vorlagen anlegen, ohne vorhandene Daten zu ersetzen:

```sh
umask 027
[ -e data/system.json ] || cp data/system.example.json data/system.json
[ -e data/users.json ] || cp data/users.example.json data/users.json
```

`data/.htaccess` enthält `Require all denied`. Apache muss für **genau dieses Verzeichnis** `AllowOverrideList Require` erlauben, sonst kann die Datei ignoriert werden. Für diese Installation ist außerdem direkt in Apache eine Sperre konfiguriert; auch versteckte Pfade wie `.git/` sind gesperrt. Beispiel für den Datenordner (absoluten Pfad anpassen):

```apache
<Directory "/var/www/apache-local/chat1/data">
    Options None
    AllowOverride None
    AllowOverrideList Require
    Require all denied
</Directory>
```

Nach dem Setup prüfen: Die Startseite muss `200` liefern; `data/users.json` und `data/system.json` müssen über HTTP gesperrt sein, auch hinter einem Reverse Proxy. Laufzeitdateien und Benutzerordner stehen in `.gitignore`. Für den aktuellen Stand braucht der Apache-Benutzer keine Schreibrechte; die Dateien sind für ihn nur lesbar. `.gitignore` schützt nicht vor HTTP-Zugriff und entfernt keine bereits eingecheckten Daten.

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
