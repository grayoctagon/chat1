# Chat1

Chat1 ist ein **Proof of Concept (PoC)** für eine PHP-Chat-Anwendung mit mehreren Benutzern. Die Anwendung soll vollständig dateibasiert arbeiten; eine relationale Datenbank ist nicht vorgesehen.

**Stand: Version 1.1** enthält Anmeldung, Profil- und Passwortänderung, persönliche Agenten und dateibasierte 1:1-Chats mit Streaming. Gruppen, Gäste und Freigaben sind geplant, aber noch nicht verfügbar.

## Geplante Chat-Funktionen

Der Einstieg orientiert sich am vertrauten ChatGPT-Ablauf: Eine Person öffnet einen Chat und spricht direkt mit einem KI-Modell. Das Teilnehmermodell ist nicht auf 1:1 beschränkt. Ein Chat kann beliebig viele menschliche Teilnehmende und mehrere KI-Agenten verbinden (N:M):

- **Direktchat:** Eine Person spricht mit einem KI-Modell.
- **Gruppenchat:** Mehrere Menschen sprechen miteinander, ohne KI.
- **Gemischter Chat:** Mehrere Menschen und ein oder mehrere KI-Agenten sprechen miteinander.
- **Agentenchat:** Mehrere KI-Agenten sprechen miteinander, ohne dass ein Mensch am Gespräch teilnehmen muss.

### Erster Umfang und Konten

**Ein neuer Chat ist ein 1:1-Chat mit genau einem Agenten.** Der Agent antwortet automatisch auf jede Nachricht des Benutzers. Antworttext erscheint schon beim Generieren. Wird der Stream unterbrochen, bleibt der angezeigte Teil bis zum Neuladen sichtbar und ist als unvollständig markiert. Im Verlauf werden nur abgeschlossene Modellantworten gespeichert. Mit **Antwort erneut versuchen** bleibt die ursprüngliche Nutzernachricht einmal im Verlauf. Gruppen, Gäste und Freigaben folgen später auf demselben Teilnehmermodell.

Es gibt keine öffentliche Registrierung. Neue Konten werden zunächst manuell in `data/users.json` mit einem per `password_hash()` erzeugten Hash angelegt. In den Kontoeinstellungen kann jedes Konto seinen Benutzernamen und sein Passwort ändern. Der Benutzername gilt sowohl für die Anmeldung als auch als Nickname im Chat. Die Benutzer-ID und bestehende Chats bleiben beim Umbenennen erhalten.

### Agenten pro Konto

Benutzer verwalten ihre eigenen Agenten in den Kontoeinstellungen. Pro Agent hinterlegen sie **Nickname, Endpunkt-URL, Protokoll, API-Token und Modell**. In der Protokollauswahl gibt es zunächst nur **OpenAI-kompatible API**. API-Tokens bleiben serverseitig. Werkzeugaufrufe sollen später pro Agent verwaltbar sein; der erste Stand enthält keine speziellen Werkzeuge.

**Optionale Modellparameter werden nur gesendet, wenn ihre Checkbox aktiviert ist.** Das gilt für das Thinking-Level (`reasoning_effort`) und das Antwortlimit (`max_completion_tokens` bei OpenAI, sonst `max_tokens`). Ohne Häkchen fehlt das jeweilige Feld vollständig im API-Request – auch wenn im Formular ein Wert angezeigt wird. Dann gilt das Standardverhalten des Anbieters.

In der Agententabelle kann man Agenten bearbeiten oder löschen. **Agent hinzufügen** legt sofort einen Entwurf (`is_draft`) an und öffnet die getrennte Eingabemaske. Unvollständige Angaben sind speicherbar. Ein Agent wird für neue Chats erst angeboten, wenn seine Angaben gültig sind und **Ist Entwurf** ausgeschaltet ist. Beim Löschen bleiben bestehende Chatverläufe erhalten.

Das **ℹ️** neben **Modell** fragt die zum eingegebenen Endpunkt gehörende `/models`-Liste ab, ohne den Agenten zu speichern. Tokenpreise werden angezeigt, wenn der Anbieter sie mitliefert. Für die offizielle OpenAI-API sind Standard-Listenpreise ausgewählter Modelle hinterlegt und mit ihrem Stand gekennzeichnet; OpenAIs `/models` liefert selbst keine Preise.

### Owner, Freigaben und Gäste

Jeder Chat gehört genau einem Plattformkonto (**Owner**) und liegt einmalig in `data/users/<owner-id>/chats/`. Jedes registrierte Konto kann zu seinen Chats einladen. Freigaben verweisen auf den bestehenden Chat; andere Benutzer bekommen keine Kopie. Auch ein reiner Agentenchat hat einen Owner mit Plattformkonto.

- **Nur lesen:** Der Owner erstellt einen Link mit einer teilbaren Freigabe-ID. Die Freigabe zeigt entweder auch künftige Nachrichten oder endet an einem vom Owner gewählten Stichtag.
- **Lesen und schreiben:** Eingeladene erhalten Schreibrechte und müssen neue Nachrichten live sehen können. Gäste ohne Konto können mit einem **wiederverwendbaren, widerrufbaren Token** beitreten. Der Owner legt ihren Nickname fest. Beim Widerruf erlischt auch der Zugriff aus laufenden Gastsitzungen.
- **Verlauf pro Freigabe:** Der Owner legt fest, ob der bisherige Verlauf sichtbar ist. Optional gilt eine Untergrenze für sichtbare Nachrichten (`not before`); bei Nur-Lesen-Freigaben ist zusätzlich eine Obergrenze (`not after`) möglich. Diese Grenzen betreffen Nachrichtenzeitpunkte, nicht die Gültigkeit des Links. Die Chat-ID allein gewährt keinen Zugriff.

### Wann KI-Agenten in Gruppen antworten

Die erste Gruppenversion reagiert nur auf einfache `@Nickname`-Erwähnungen wie `@chatGPT` oder `@qwen4`, noch ohne Hervorhebung oder Vorschläge beim Tippen. Später soll der Owner pro Chat alternativ einen Analysemodus aktivieren können: Jede Nachricht geht an alle beteiligten Agenten, und jeder Agent kann sich für **keine Antwort** entscheiden. Wie der Agent diese Entscheidung signalisiert (z. B. per Tool-Aufruf), bleibt offen.

## Projektstruktur

```text
chat1/
├── index.php                       # Einstieg und Formularaktionen
├── app/                            # PHP-Logik und Ansichten
├── assets/                         # Oberfläche (CSS und JavaScript)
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
- **`users.json`** enthält die Schemaversion und das Array `users`. Geplante Felder pro Konto: `id` (Hex-String, inklusive eventueller führender Nullen), `username` (Login und Nickname im Chat), `password_hash`, `last_logins` (Array erfolgreicher Anmeldungen) und `last_pw_check` (Zeitpunkt der letzten erfolgreichen Passwortprüfung, bis dahin `null`). Zeitpunkte werden als ISO 8601 in UTC gespeichert. Passwörter werden nie im Klartext gespeichert oder geloggt. Neue Passwörter werden mit `password_hash()` und Argon2id gespeichert; bereits gespeicherte bcrypt-Hashes bleiben für bestehende Konten verwendbar.
- **`users/<user-id>/`** trennt Chats, Agentenerinnerungen, Notizen und Einstellungen pro Konto. Der Pfad wird nie aus dem Benutzernamen oder einer ungeprüften Anfrage gebildet. Version 1 prüft den Zugriff anhand des angemeldeten Kontos. Für spätere Gäste ist die Berechtigung aus einem gültigen Einladungs-Token vorgesehen. Eine ID allein ist kein Berechtigungsnachweis.
- **ID-Vergabe (geplant):** Mit kryptografisch sicheren Zufallswerten bei vier kleingeschriebenen Hex-Zeichen beginnen. Nach 20 erfolglosen Versuchen die Länge um eins erhöhen und erneut bis zu 20-mal versuchen. Prüfung und Reservierung müssen unter derselben exklusiven Sperre erfolgen, damit parallele Anfragen weder die gleiche ID noch den gleichen Benutzerordner erhalten. Dabei sowohl `users.json` als auch bereits vorhandene Verzeichnisse berücksichtigen.

## Installation

Voraussetzung ist Apache 2.4 mit PHP 8.3 (Argon2id-Unterstützung) und aktivierten HTTP-Streams (`allow_url_fopen`). Es werden weder Composer-Pakete noch eine Datenbank benötigt. Nach einem frischen Checkout die beiden aktiven Dateien aus den Vorlagen anlegen, ohne vorhandene Daten zu ersetzen:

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

Nach dem Setup prüfen: Die Startseite muss HTTP 200 liefern, während `data/users.json` und `data/system.json` per HTTP nicht abrufbar sein dürfen. Bei einem Reverse Proxy auch über dessen Adresse testen. Liegt ein Git-Checkout im Webroot, müssen `.git/` und lokale Betriebsnotizen ebenfalls für HTTP gesperrt sein. Die `.gitignore` hält Laufzeitdaten, Benutzerordner und lokale Betriebsnotizen aus Git heraus; sie schützt diese Dateien nicht vor HTTP-Zugriff.

### Startkonto `admin`

Die Beispiel-Kontodatei enthält **`admin`** mit dem Startpasswort **`changeme`** als Passwort-Hash. Für die erste Anmeldung werden nur Benutzername und Passwort benötigt. **Das Startpasswort möglichst sofort in den Kontoeinstellungen ändern.** `admin` hat in Version 1 keine Sonderrechte.

Für eine öffentlich erreichbare Installation das bekannte Startpasswort möglichst vor der Freigabe ersetzen oder den Startkonto-Eintrag entfernen und ein eigenes Konto anlegen.

### Weitere Konten manuell einrichten

1. In `data/users.json` einen Eintrag im Array `users` ergänzen: `id` (eindeutig, zunächst vier kleine Hex-Zeichen als String), `username` (eindeutig, ohne Beachtung der Groß-/Kleinschreibung), `password_hash`, `last_logins: []` und `last_pw_check: null`. Nur den Hash eintragen, niemals das Passwort. Das Passwort muss 16–128 UTF-8-Bytes lang sein.
2. Für den Hash kann man das Passwort in Bash verdeckt einlesen und via stdin an PHP geben:

   ```bash
   read -rs -p 'Neues Passwort: ' chat1_password
   printf '\n'
   printf '%s' "$chat1_password" | php -r '$p = stream_get_contents(STDIN); if (strlen($p) < 16 || strlen($p) > 128 || !preg_match("//u", $p)) { fwrite(STDERR, "16–128 UTF-8-Bytes erforderlich.\n"); exit(1); } echo password_hash($p, PASSWORD_ARGON2ID), PHP_EOL;'
   unset chat1_password
   ```

3. Den Datenordner vor Beginn für den Webserver-Prozess einrichten: Schreibzugriff auf `data/` für Sperrdateien und den atomaren Austausch von `users.json` sowie auf `data/users/` für Benutzerordner. `users.json` muss durch den Webserver ersetzbar sein. `system.json`, `.htaccess` und Vorlagen sollen für ihn nur lesbar und gegen Austausch geschützt sein, z. B. mit einem Sticky Bit auf `data/` und unterschiedlichen Eigentümern. Für andere lokale Benutzer keine Rechte gewähren. Die Benutzerordner und -dateien entstehen bei der ersten Anmeldung; PHP-Sitzungen liegen in `data/sessions/`.
4. Über HTTPS anmelden und unter **Einstellungen** einen Agenten anlegen. `session_cookie_secure` bleibt dafür `true`; `false` ist nur für isolierte lokale HTTP-Entwicklung gedacht.

### Modell-Endpunkte

Öffentliche HTTPS-Endpunkte lassen sich frei eingeben; verwende die vollständige Chat-Completions-URL des Anbieters. Beim Senden verbindet sich Chat1 mit einer geprüften öffentlichen IP-Adresse und prüft das TLS-Zertifikat gegen den Domainnamen. Lokale Loopback-Endpunkte sind nur als Ausnahmen unter `allowed_agent_endpoints` in `data/system.json` zugelassen und dürfen dort auch HTTP verwenden. Weiterleitungen des Modellservers werden nicht verfolgt. API-Tokens stehen aktuell in den geschützten Benutzereinstellungen; sie werden nicht an den Browser zurückgegeben. Die jüngeren Nachrichten bleiben im Modellkontext (bis zu 30 Nachrichten, maximal 96 kB); der gespeicherte Verlauf bleibt vollständig.

Chat1 streamt Antworten per Server-Sent Events (SSE) über einen authentifizierten POST. Reverse Proxies sollten `text/event-stream` ohne Pufferung weiterleiten. Ohne JavaScript oder wenn der Modellserver nur eine vollständige JSON-Antwort liefert, erscheint der Text am Ende der Anfrage.

## Was vor einem Produktiveinsatz anders gelöst werden sollte

- **Daten außerhalb des Webroots:** Nicht allein auf `.htaccess` und korrekte Proxy-Regeln verlassen. Den Datenordner außerhalb der öffentlich ausgelieferten Pfade ablegen und App-Prozesse mit eigenen, minimalen Dateirechten betreiben.
- **Dateizugriffe und Skalierung:** `users.json` ist ein gemeinsamer Engpass. Für zuverlässige Schreibzugriffe sind eine stabile Sperrdatei, atomarer Austausch im selben Dateisystem und Wiederherstellung nach Teilfehlern nötig. Mehrere Server brauchen zusätzlich eine abgestimmte Speicherstrategie.
- **Kurze IDs und Benutzertrennung:** Vier Hex-Zeichen sind leicht aufzuzählen. Für öffentlich sichtbare IDs längere Zufallswerte verwenden und in jedem Fall jeden Zugriff pro Konto autorisieren.
- **Anmeldung und Browser-Sicherheit:** Sichere Session-Cookies, CSRF-Schutz, Schutz gegen Brute Force, Eingabeprüfung und kontextgerechtes HTML-Escaping prüfen und den Schutz pro Deployment erweitern. Version 1 verwendet Session-Cookies, CSRF-Tokens, ein einfaches Login-Limit und rendert Chattext ohne HTML.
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
