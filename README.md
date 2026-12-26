# Chat1

Chat1 ist ein **Proof of Concept (PoC)** für eine PHP-Chat-Anwendung mit mehreren Benutzern. Die Anwendung soll vollständig dateibasiert arbeiten; eine relationale Datenbank ist nicht vorgesehen.

**Stand: Version 1.2** enthält persönliche Agenten, 1:1-Chats mit Streaming, Gruppen mit mehreren Konten und Agenten sowie Gast- und Nur-Lesen-Freigaben.

## Chat-Funktionen

Der Einstieg orientiert sich am vertrauten ChatGPT-Ablauf: Eine Person öffnet einen Chat und spricht direkt mit einem KI-Modell. Das Teilnehmermodell ist nicht auf 1:1 beschränkt. Ein Chat kann beliebig viele menschliche Teilnehmende und mehrere KI-Agenten verbinden (N:M):

- **Direktchat:** Eine Person spricht mit einem KI-Modell.
- **Gruppenchat:** Mehrere Menschen sprechen miteinander, ohne KI.
- **Gemischter Chat:** Mehrere Menschen und ein oder mehrere KI-Agenten sprechen miteinander.
- **Gruppe mit mehreren Agenten:** Der Owner kann mehrere Agenten in denselben Chat setzen und mit einer Nachricht gezielt ansprechen. Automatisch initiierte Agentenrunden ohne menschliche Nachricht sind noch nicht implementiert.

### Erster Umfang und Konten

Über **☰** neben **Neuer Chat** lassen sich beliebig viele der eigenen einsatzbereiten Agenten auswählen. Der erste ist vorausgewählt. Ohne Häkchen startet der Chat nur mit dem Owner. Beim Überfahren der Buttons zeigt ein Tooltip die aktuelle Auswahl. Die Teilnehmer können später geändert werden.

Antworttext erscheint schon beim Generieren. Wird der Stream unterbrochen, bleibt der angezeigte Teil bis zum Neuladen sichtbar und ist als unvollständig markiert. Im Verlauf werden nur abgeschlossene Modellantworten gespeichert. **Antwort erneut versuchen** dupliziert weder die Nutzernachricht noch bereits abgeschlossene Antworten zur gleichen Nachricht.

Über **☰** neben einem Chat im Verlauf lässt sich dieser in einem neuen Tab öffnen. Nur der Owner kann ihn umbenennen oder nach Bestätigung endgültig für alle Teilnehmer löschen. Dabei werden auch die Freigabelinks ungültig.

Es gibt keine öffentliche Registrierung. Neue Konten werden zunächst manuell in `data/users.json` mit einem per `password_hash()` erzeugten Hash angelegt. In den Kontoeinstellungen kann jedes Konto seinen Benutzernamen und sein Passwort ändern. Der Benutzername gilt sowohl für die Anmeldung als auch als Nickname im Chat. Die Benutzer-ID und bestehende Chats bleiben beim Umbenennen erhalten.

### Agenten pro Konto

Benutzer verwalten ihre eigenen Agenten in den Kontoeinstellungen. Pro Agent hinterlegen sie **Nickname, Endpunkt-URL, Protokoll, API-Token und Modell**. Die verfügbaren Tools bestimmt die zugewiesene Persona. Unter **Agenten → Bearbeiten → Protokoll** stehen zwei Optionen zur Wahl:

- **OpenAI – Chat Completions** (`/v1/chat/completions`, Standard): für bestehende Agenten und kompatible Modellserver.
- **OpenAI – Responses API** (`/v1/responses`): zum Beispiel für `gpt-5.6-sol` mit aktivierten Tools und Thinking-Level „Mittel“. Chat1 sendet `store: false` und stellt den sichtbaren Verlauf selbst zusammen. Bei einer Bestätigung oder einem Schreibzugriff speichert Chat1 die zur Fortsetzung benötigten Ausgabeelemente vorübergehend in der geschützten Chatdatei.

Beide Protokolle unterstützen Streaming und Tool-Aufrufe. Beim Wechsel passt das Formular die Standardendung der URL an. Andere Pfade bleiben unverändert. API-Tokens bleiben serverseitig. Beim Wechsel zwischen den beiden offiziellen OpenAI-URLs bleibt der gespeicherte Token erhalten. Bei anderen URL-Änderungen musst du ihn neu eingeben.

**Optionale Modellparameter werden nur gesendet, wenn ihre Checkbox aktiviert ist.** Chat Completions verwendet `reasoning_effort` und `max_completion_tokens` (bei anderen Anbietern `max_tokens`), die Responses API verwendet `reasoning.effort` und `max_output_tokens`. Ohne Häkchen fehlt das jeweilige Feld vollständig im API-Request – auch wenn im Formular ein Wert angezeigt wird. Dann gilt das Standardverhalten des Anbieters.

**Agent hinzufügen** legt sofort einen Entwurf (`is_draft`) an und öffnet die getrennte Eingabemaske. Unvollständige Angaben sind speicherbar. Ein Agent wird für neue Chats erst angeboten, wenn seine Angaben gültig sind und **Ist Entwurf** ausgeschaltet ist. Beim Löschen bleiben bestehende Chatverläufe erhalten.

Mit **Duplizieren** in der Agententabelle erstellst du eine eigenständig bearbeitbare Kopie mit neuer ID und dem Namenszusatz `(Kopie vom YYYY-MM-DD)`. Alle gespeicherten Einstellungen einschließlich API-Token und Entwurfsstatus bleiben erhalten. Ist eine Persona verknüpft, verwenden Original und Kopie dieselbe Persona und damit dieselben Memories.

Das **ℹ️** neben **Modell** fragt die zum eingegebenen Endpunkt gehörende `/models`-Liste ab, ohne den Agenten zu speichern. Tokenpreise werden angezeigt, wenn der Anbieter sie mitliefert. Für die offizielle OpenAI-API sind Standard-Listenpreise ausgewählter Modelle hinterlegt und mit ihrem Stand gekennzeichnet; OpenAIs `/models` liefert selbst keine Preise.

### Personas und Systemprompts

**Duplizieren** erstellt eine eigenständige Persona mit dem Namenszusatz `(Kopie vom YYYY-MM-DD)`. Beschreibung, Systemprompt und alle Tool-Einstellungen werden übernommen. Agenten bleiben ausschließlich mit dem Original verknüpft. Im Dialog wählst du, ob die aktiven Memories als unabhängige Kopien mit neuen IDs übernommen werden sollen. Der Papierkorb wird nicht kopiert.

Unter **Einstellungen → Personas** kannst du einen Systemprompt anlegen und für mehrere Agenten verwenden. Name und Beschreibung dienen nur der Übersicht. Unter **Agenten → Bearbeiten** wählst du aus, welcher Systemprompt gilt:

- **Ohne Persona:** Das Feld für den eigenen Systemprompt des Agenten ist sichtbar.
- **Mit Persona:** Nur der Systemprompt der Persona gilt. Der eigene Prompt bleibt gespeichert und wird erst wieder angezeigt und verwendet, wenn du „Ohne Persona“ auswählst.

Chat1 sendet den aktiven Prompt bei Chat Completions als `system`-Nachricht, bei Responses als `instructions`. Agenten- und Persona-Prompt werden nicht kombiniert. Bleibt der Prompt einschließlich optionaler Tool-Hinweise leer, entfällt er vollständig.

Änderungen gelten ab der nächsten Anfrage, auch in bestehenden Chats. Beim Löschen einer Persona bleiben die Agenten und ihre eigenen Systemprompts erhalten. Die Prompts stehen in der `user-settings.json` des Owners, nicht im Chatverlauf. Da das Modell sie erhält und in Antworten wiedergeben kann, gehören keine Geheimnisse hinein.

### Tool-Aufrufe

Unter **Einstellungen → Personas → Bearbeiten → Tools** stehen die Gruppen **Datum und Uhrzeit**, **Memories**, **Notizen** und **Webzugriff**. Für lokal ausgeführte Funktionen gibt es drei Einstellungen:

- **Deaktiviert** (Standard für neue Funktionen): Das Modell bekommt die Funktion nicht angeboten und kann sie nicht ausführen.
- **Mit Bestätigung:** Nur der Chat-Owner kann die konkreten Argumente prüfen und im Chat **Erlauben** oder **Ablehnen**. Die Entscheidung gilt für genau einen Aufruf, auch bei mehreren Aufrufen in einer Antwort. Bei Ablehnung läuft das Tool nicht. Das Modell erhält den Fehlercode `user_denied` und kann seine Antwort fortsetzen.
- **Automatisch:** Das Tool wird ohne Rückfrage ausgeführt. Bereits aktivierte Uhrzeit-Tools behalten dieses Verhalten.

Mit **Beschreibung an Systemprompt anhängen** ergänzt Chat1 pro Gruppe Hinweise zu den aktivierten Funktionen. Der gespeicherte Prompt bleibt unverändert. **ℹ️** zeigt beim Überfahren den Text, beim Anklicken öffnet sich ein Dialog zum Kopieren. Ohne aktive Funktionen wird kein Hinweis angehängt. Die Beschreibungen erteilen selbst keine Rechte.

Der Stream endet vor einer Rückfrage. Die Entscheidung übermittelt nur die Referenz auf den gespeicherten Aufruf und die Auswahl, keine veränderbaren Tool-Argumente. Chat1 prüft die Berechtigungen erneut und setzt die ursprüngliche Anfrage im Sichtbereich des ursprünglichen Autors fort. Für Wiederholungen nach einem Modellfehler bleiben bereits ausgeführte Schreibvorgänge mit ihrem Ergebnis gespeichert. Nach der abgeschlossenen Antwort entfällt der Fortsetzungszustand. Ohne aktive Tools sendet Chat1 keine Tool-Parameter.

Das rein lesende Tool `get_current_datetime` verwendet die Serveruhr und die Zeitzone des fragenden Browsers. Fehlt sie oder ist sie ungültig, gilt die Projektzeitzone. Das Ergebnis enthält den ISO-8601-Zeitpunkt mit UTC-Offset (`datetime`) und den Namen der verwendeten Zeitzone (`timezone`).

Die aufklappbare Zeile im Chat zeigt Status und Laufzeit. Das JSON enthält den Tool-Namen, die vom Modell übergebenen Argumente und genau das Ergebnis, das Chat1 an das Modell zurückgibt. Nur die Einrückung dient der Lesbarkeit. Ungültiges JSON in den Argumenten erscheint als Originaltext. Für ältere Aufrufe bleiben die damals gespeicherten Details sichtbar; fehlende Zeitzonennamen erscheinen als `null`.

**Sichtbarkeit:** Vor der Entscheidung sieht nur der Owner die Freigabeanfrage. Im abgeschlossenen Verlauf sind Argumente und Ergebnis für alle Leser der jeweiligen Antwort sichtbar, auch bei Ablehnung und über Freigabelinks. In Gruppenchats können andere Schreibberechtigte die Tools des Owners über den Agenten auslösen. Aktiviere dort nur Zugriffe, deren Inhalte mit den Teilnehmern geteilt werden dürfen. Zugangsdaten und interne Informationen gehören weder in die Argumente noch in den Rückgabewert.

Chat1 setzt bei Chat Completions gestreamte Aufrufe nach Index zusammen und übernimmt bei Responses die Aufrufe aus dem abgeschlossenen Ergebnis. Chat1 prüft die Aufrufe gegen die Tool-Auswahl der Persona und gibt die Ergebnisse mit der jeweiligen Aufruf-ID an das Modell zurück. Pro Agentenantwort sind höchstens drei Runden mit insgesamt sechs lokal ausgeführten Tool-Aufrufen möglich. Anbieterinterne Suchaktionen zählen separat. Auch Antworten ohne Streaming werden unterstützt.

**Neue Tools:** In `app/tools.php` mit einer Gruppe registrieren (Gruppentexte in `app/personas.php`), im Handler die Argumente prüfen und einen JSON-kompatiblen Wert zurückgeben. Chat1 serialisiert das Ergebnis einmal und verwendet es für beide Protokolle sowie für die Anzeige. Die Originalargumente und das Ergebnis bleiben als JSON erhalten, damit etwa `{}` und `[]` auch nach dem Neuladen unterscheidbar bleiben. Eine eigene Darstellung pro Tool ist nicht nötig.

**Tool-Verlauf für das Modell:** Bei Folgefragen bekommt der Agent seine abgeschlossenen Aufrufe in zeitlicher Reihenfolge vor der jeweiligen Antwort, mit Argumenten und den damals gespeicherten Ergebnissen (auch Fehler und Ablehnungen). Chat1 führt die Aufrufe dafür nicht erneut aus. Das funktioniert auch in bestehenden Chats und mit ausgelagerten Ergebnissen. Bei OpenAI-Suchaktionen sieht der Agent die von der API gelieferten Details, etwa `open_page` oder `search`, als Ergebnis des Verlaufsnamens `web_search_openai`. Daraus entstehen keine neuen Tool-Rechte.

Das Freigabezeitfenster des Fragenden gilt auch für Tool-Daten. Andere Agenten erhalten die sichtbaren Antworttexte, nicht die Tool-Protokolle fremder Agenten. Die ursprüngliche Memory-Liste bleibt auf die jeweilige Persona beschränkt. Reguläre Tool-Daten teilen sich das Kontextbudget mit den Nachrichten (zuletzt 30 Nachrichten, 96.000 Bytes). Passt ein Ergebnis nicht mehr hinein oder fehlt die Archivdatei, kennzeichnet Chat1 die Auslassung mit `history_result_omitted`, sofern der Aufruf noch Platz hat. Der gespeicherte Verlauf bleibt unverändert.

**Speicher:** Bis einschließlich 2.048 UTF-8-Bytes bleibt das serialisierte Ergebnis in `result_json`. Größere Ergebnisse liegen verlustfrei als gzip-Datei neben der Chatdatei (`<chat-id>.json.tools/<sha256>.json.gz`). In `tool_activity` steht dann `result_ref`. Beim Aufklappen prüft der Server erneut die Freigabe und das Zeitfenster der Nachricht. Für Modell-Fortsetzungen wird das identische JSON geladen. Chat und zugehörigen Ordner gemeinsam sichern; beim Löschen des Chats wird beides entfernt. Keine rückwirkende Migration alter Chats.

### Webzugriff

Beide Funktionen sind pro Persona standardmäßig aus. Der optionale Prompt-Zusatz beschreibt nur die für den Agenten verfügbaren Funktionen. Bei bekannten URLs soll der Agent zuerst `web_fetch` verwenden und bei ausreichendem Inhalt direkt antworten. Die zusätzliche Suche ist für ausdrücklich gewünschte Vergleiche, unabhängige Prüfung oder noch fehlende Informationen gedacht, nicht zum Umgehen einer Ablehnung. Die Priorität steht auch in der Funktionsbeschreibung von `web_fetch`, wenn der Prompt-Zusatz ausgeschaltet ist. Sie ist eine Anweisung an das Modell, keine technische Zwangssteuerung.

- **`web_search_openai`** (Checkbox): [OpenAI-Websuche](https://developers.openai.com/api/docs/guides/tools-web-search) ohne Rückfrage pro Suche. An der offiziellen Responses-URL entscheidet das Modell selbst. Bei Chat Completions nur mit `gpt-5-search-api` an der offiziellen URL; das Suchmodell sucht grundsätzlich bei jeder Anfrage, auch wenn Chat1 keine Optionen mitsendet. Für Chats ohne Websuche ein normales Modell wählen. Andere Endpunkte und Modelle werden nicht umgestellt. Nicht jede Kombination mit weiteren Tools wird unterstützt. Suchanfragen können Kosten verursachen.
- **Anzeige:** Bei Responses zeigt der Chat die gelieferten `web_search_call`-Daten einschließlich verfügbarer Quellen. Bei Chat Completions sieht man die zurückgegebenen `annotations`. `arguments: null` bedeutet, dass es keinen lokalen Funktionsaufruf gab. Die internen Suchergebnisse sind nicht vollständig einsehbar. Quellenlinks erscheinen am Text, bei fehlender Position am Ende.
- **`web_fetch`** (deaktiviert, mit Bestätigung oder automatisch): Öffentliche HTTP(S)-Seiten abrufen, auch mit lokalen Modellen, die Funktionsaufrufe unterstützen. Nur GET, ohne Anmeldung, Cookies, Browser oder JavaScript. Der Link zur abgerufenen Seite steht am Ende der Antwort.
- **Formate:** `markdown` (Standard, lesbarer Hauptinhalt), `text` (reiner Text), `raw` (dekodierter Quelltext) und `extract` (CSS-Selektor, pro Treffer Text und optional ausgewählte HTML-Attribute). Beispiel:

```json
{"url":"https://www.php.net/","format":"extract","selector":"a[href]","attributes":["href"],"limit":5000}
```

Der Abruf hat ein Gesamtzeitlimit von 30 Sekunden, maximal fünf Weiterleitungen und 10 MiB vor und nach gzip-Dekomprimierung. `limit` begrenzt das gesamte erfolgreiche Ergebnis einschließlich Metadaten auf höchstens 51.200 UTF-8-Bytes. Bei `truncated: true` den Wert von `next_offset` als `offset` übergeben (Zeichen, bei `extract` Treffer; jeweils ab 0). Ein einzelner zu großer Treffer erfordert einen engeren Selektor. Kein Seiten-Cache: Bei jedem Aufruf wird neu geladen, der Inhalt kann sich zwischen Abrufen ändern.

**Sicherheit:** Auch nach Weiterleitungen werden nicht öffentliche Ziele abgewiesen; Verbindungen gehen direkt an die überprüfte IP. Seiteninhalte sind nicht vertrauenswürdig und können Anweisungen zur Manipulation des Modells enthalten. Keine vertraulichen Daten in URLs übermitteln. Bei sensiblen Personas und in Gruppen empfiehlt sich die Bestätigung vor dem Abruf. Für Produktion zusätzlich ausgehende Verbindungen auf Netzwerkebene begrenzen.

### Memories und Notizen

**Memories** sind das Gedächtnis der Persona. Mehrere Agenten derselben Persona teilen es. **Notizen** sind das Notizbuch des Chat-Owners, z. B. für Einkaufslisten, und stehen seinen entsprechend berechtigten Personas zur Verfügung. Die Daten stehen getrennt in `agent-memories.json` und `notes.json`. Konto und Persona werden serverseitig bestimmt.

#### Eigene Einträge verwalten

Über **Apps → 📋 Notizen** in der Seitenleiste öffnest du deine Notizen direkt im Hauptbereich (`?view=notes`). Die Liste erscheint sofort. Zum Wechseln zurück klickst du im Verlauf auf einen Chat.

In den **Einstellungen** sind **Memories** und **Notizen** zwei eigenständige, aufklappbare Bereiche. Wähle bei Memories zuerst die Persona. Beide Zugänge zu den Notizen zeigen dieselben Einträge des angemeldeten Kontos. Die Ansicht ist unabhängig von den Tool-Rechten der Agenten.

- **Hinzufügen:** Das grüne ✚ rechts in der Tab-Leiste öffnet ein leeres Formular für Titel und Inhalt. Erst **Speichern** legt den Eintrag an und zeigt ihn unter **Auflisten**. Bei Memories gilt die ausgewählte Persona.
- **Auflisten:** Einen Titel aufklappen, um Inhalt und ID zu sehen.
- **Zeitstempel:** Beim Überfahren oder Antippen eines Eintrags erscheint das Erstelldatum in der lokalen Zeitzone des Browsers (ISO 8601). Ein Sternchen zeigt an, dass sich Titel oder Inhalt geändert haben. Fahre über das Sternchen oder tippe darauf, um die letzte Änderung zu sehen. Für neu importierte Einträge gilt der Importzeitpunkt.
- **Suche:** Die Liste beim Tippen nach Titel und Inhalt filtern, unabhängig von Groß- und Kleinschreibung. Der Suchtext bleibt im Browser.
- **Bearbeiten:** Unter **Auflisten** und **Suche** öffnet ✏️ rechts neben dem Titel die Eingabefelder für Titel und Inhalt. **Speichern** aktualisiert den Eintrag und die Suchtreffer. **Abbrechen** verwirft die Änderungen.
- **Löschen:** 🗑️ rechts neben dem Stift verschiebt den Eintrag nach Bestätigung in den **Papierkorb**. Dort bleibt er, bis du ihn **wiederherstellst** oder nach erneuter Bestätigung **endgültig löschst**. Beim Wiederherstellen bleiben ID und Zeitstempel erhalten.
- **Export/Import:** Aktive Einträge und Papierkorb haben getrennte Bereiche und JSON-Dateien (maximal 1 MB pro Import). Ein Papierkorb-Import legt keine aktiven Einträge an. Die Suche schränkt den Export nicht ein. Um Memories zu übertragen, bei der Quellpersona exportieren, zur Zielpersona wechseln und die Datei dort importieren.

Der Export enthält `schema_version: 1` und ein Array namens `memories` oder `notes` mit ID, Titel und Inhalt. Papierkorb-Exporte verwenden stattdessen `memories_trash` oder `notes_trash`. Der Import vergibt neue IDs und überschreibt nichts. Einträge mit identischem Titel **und** Inhalt werden im jeweiligen Ziel übersprungen. Ist ein Eintrag ungültig, wird die gesamte Datei abgelehnt. Die JSON-Datei enthält die Texte im Klartext.

Intern liegen gelöschte Einträge in einem eigenen Array `trash` in der jeweiligen JSON-Datei. So genügt zum Verschieben ein einziger atomarer Schreibvorgang. Nur das zugehörige Konto kann den Papierkorb einsehen und verwalten, bei Memories getrennt nach Persona. Gelöschte Einträge fehlen in Liste, Suche und allen Agenten-Tools. Bereits gespeicherte Chatverläufe und frühere Exporte bleiben unverändert.

#### Tools für Agenten

Beide Gruppen verwenden dieselben Operationen mit dem Präfix `memory_` bzw. `note_`:

- `list` liefert IDs und Titel, `search` sucht nach einem Text in Titel und Inhalt ohne Beachtung der Großschreibung und liefert ebenfalls IDs und Titel.
- `read` liest den Eintrag per ID oder eindeutigem, vollständigem Titel.
- `create` benötigt Titel und Inhalt. `update` ersetzt per ID nur die angegebenen Felder. `delete` verschiebt den Eintrag per ID in den Papierkorb. Agenten können nichts endgültig löschen oder wiederherstellen.
- `summarize` wählt lokal bis zu drei aussagekräftige Sätze des Eintrags aus (maximal 480 Zeichen plus Auslassungszeichen). Das Original bleibt unverändert; dafür gibt es keinen separaten Modellaufruf.

**Beim Chatstart automatisch Memories auflisten** ist standardmäßig ausgeschaltet. Ist die Option aktiv, ruft Chat1 vor der ersten Nachricht einmal pro Persona `memory_list` auf. Im Verlauf heißt dieser automatische Aufruf `memory_list_all_at_new_chat`. Beide liefern dieselben IDs und Titel ohne Detailtexte. Ob der Agent selbst `memory_list` aufrufen darf, stellst du separat unter „Auflisten“ ein.

Die Liste ist für alle Leser dieses Teils des Verlaufs sichtbar und steht nicht im Systemprompt. Beim Neuladen bleibt das damalige Ergebnis unverändert, auch bei älteren Chats mit reinen Titellisten. Der Agent kann Details per ID über `memory_read` nachlesen, wenn diese Funktion freigegeben ist.

Schreibe den Titel so, dass die Kernaussage auch ohne den Inhalt verständlich ist. Er darf ein ganzer Satz sein. Setze die wichtigsten Suchbegriffe in Klammern ans Ende. In `content` stehen die Details, die der Agent bei Bedarf nachlesen kann.

**Fiktives Beispiel einer Erinnerung:**

```json
{
  "id": "f2a4d8c0b763451e9f081a6b27dc539e",
  "title": "Garten: Nora zieht auf ihrem Ostbalkon Küchenkräuter im Halbschatten (Balkongarten Petersilie Schnittlauch Minze)",
  "content": "Der Balkon bekommt nur bis etwa zehn Uhr direkte Sonne. Petersilie und Schnittlauch wachsen zusammen in einem 60 cm langen Kasten. Die Minze steht in einem eigenen Topf, weil sie sich sonst zu stark ausbreitet. Bei Pflanzvorschlägen für Nora berücksichtigen, dass sie die Kästen nur von der Balkonseite aus gießen kann."
}
```

**Ergebnis von `memory_list` und `memory_list_all_at_new_chat`:**

```json
[
  {
    "id": "f2a4d8c0b763451e9f081a6b27dc539e",
    "title": "Garten: Nora zieht auf ihrem Ostbalkon Küchenkräuter im Halbschatten (Balkongarten Petersilie Schnittlauch Minze)"
  }
]
```

Das [PHP-Beispiel](examples/memory.php) lässt sich mit `php examples/memory.php` ausführen. Es verwendet nur die fiktiven Daten oben.

### Owner, Freigaben und Gäste

Jeder Chat gehört genau einem Plattformkonto (**Owner**) und liegt einmalig in `data/users/<owner-id>/chats/`. Über **Teilen 📤** öffnet der Owner den Dialog **Teilnehmer und Freigaben**. Dort kann er Plattformkonten per Benutzername hinzufügen oder entfernen, eigene KI-Agenten hinzufügen sowie Freigabelinks erstellen, erneut kopieren oder widerrufen. Eingeladene Plattformkonten finden den Chat in ihrer Seitenleiste. Freigaben verweisen auf den bestehenden Chat; es entstehen keine Kopien.

- **Nur lesen:** Der Owner erstellt einen Link mit einer teilbaren Freigabe-ID. Ohne Obergrenze erscheinen neue Nachrichten während des Lesens; mit Obergrenze zeigt der Link nur Nachrichten bis zum eingestellten Zeitpunkt.
- **Lesen und schreiben:** Eingeladene Konten und Gäste sehen neue Nachrichten ohne Neuladen. Gäste ohne Konto treten mit einem wiederverwendbaren Token und dem vom Owner vergebenen Nickname bei. Der Token steht im URL-Fragment; zum erneuten Kopieren leitet die Anwendung ihn mit dem lokalen Schlüssel in `data/share-links.json` ab. Bereits verschickte ältere Links bleiben gültig. Beim Widerruf verlieren alle Links dieser Freigabe und bereits beigetretene Sitzungen den Zugang.
- **Verlauf pro Einladung:** Der Owner legt fest, ob der bisherige Verlauf sichtbar ist. Optional gilt eine Untergrenze für sichtbare Nachrichten (`not before`); bei Nur-Lesen-Links ist zusätzlich eine Obergrenze (`not after`) möglich. Die Eingabe erfolgt in der konfigurierten Projektzeitzone. Die Grenzen betreffen Nachrichtenzeitpunkte, nicht die Gültigkeit des Links, und redigieren keine Zitate in freigegebenen Nachrichten. Chat- und Freigabe-ID allein gewähren keinen Zugriff.

### Wann KI-Agenten antworten

Ist genau ein KI-Agent der einzige schreibberechtigte Teilnehmer neben dem Owner, antwortet er automatisch. Die Regel ergibt sich bei jeder Nachricht aus den aktuellen Teilnehmern und Freigaben, nicht aus einem gespeicherten Chattyp. Nur-Lesen-Links zählen nicht; Gastlinks mit Schreibrecht zählen ab ihrer Erstellung bis zum Widerruf. In allen anderen Chats antworten KI-Agenten nur auf `@Nickname`. Bei mehreren Erwähnungen antworten sie nacheinander. Der Modellkontext enthält nur Nachrichten, die der auslösende Teilnehmer sehen darf. Automatische Folgeantworten zwischen Agenten, Hervorhebungen, Eingabevorschläge und ein Analysemodus mit **keine Antwort** bleiben spätere Funktionen.

## Projektstruktur

```text
chat1/
├── index.php                       # Einstieg und Formularaktionen
├── app/                            # PHP-Logik, Ansichten und Web-Abrufhelfer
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
- **`users/<user-id>/`** trennt Chats, Agentenerinnerungen, Notizen und Einstellungen pro Konto. Der Pfad wird nie aus dem Benutzernamen oder einer ungeprüften Anfrage gebildet. Teilnehmer und Freigaben liegen direkt in der Chatdatei. Zugriff und Zeitgrenzen werden pro Anfrage geprüft. Bestehende 1:1-Chats benötigen keine Migration.
- **ID-Vergabe (geplant):** Mit kryptografisch sicheren Zufallswerten bei vier kleingeschriebenen Hex-Zeichen beginnen. Nach 20 erfolglosen Versuchen die Länge um eins erhöhen und erneut bis zu 20-mal versuchen. Prüfung und Reservierung müssen unter derselben exklusiven Sperre erfolgen, damit parallele Anfragen weder die gleiche ID noch den gleichen Benutzerordner erhalten. Dabei sowohl `users.json` als auch bereits vorhandene Verzeichnisse berücksichtigen.

## Installation

Voraussetzung ist Apache 2.4 mit PHP 8.3 (Argon2id-Unterstützung) und aktivierten HTTP-Streams (`allow_url_fopen`). Es werden weder Composer-Pakete noch eine Datenbank benötigt. Für die Tool-Speicherung ist PHP-zlib erforderlich. Nur für `web_fetch` zusätzlich PHP-`proc_open` und `/usr/bin/python3` mit Beautiful Soup, Soup Sieve, lxml und html2text (unter Debian/Ubuntu: `python3-bs4 python3-soupsieve python3-lxml python3-html2text`). Der Helfer wird als separater Prozess ohne Shell gestartet, nicht als Webdienst.

Nach einem frischen Checkout die beiden aktiven Dateien aus den Vorlagen anlegen, ohne vorhandene Daten zu ersetzen:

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

Öffentliche HTTPS-Endpunkte lassen sich frei eingeben; verwende die zum gewählten Protokoll passende vollständige URL des Anbieters. Beim Senden verbindet sich Chat1 mit einer geprüften öffentlichen IP-Adresse und prüft das TLS-Zertifikat gegen den Domainnamen. Lokale Loopback-Endpunkte sind nur als Ausnahmen unter `allowed_agent_endpoints` in `data/system.json` zugelassen und dürfen dort auch HTTP verwenden. Weiterleitungen des Modellservers werden nicht verfolgt. API-Tokens stehen aktuell in den geschützten Benutzereinstellungen; sie werden nicht an den Browser zurückgegeben. Die jüngeren Nachrichten bleiben im Modellkontext (bis zu 30 Nachrichten, maximal 96 kB); der gespeicherte Verlauf bleibt vollständig.

Chat1 streamt Antworten per Server-Sent Events (SSE) über einen authentifizierten POST. Reverse Proxies sollten `text/event-stream` ohne Pufferung weiterleiten. Ohne JavaScript oder wenn der Modellserver nur eine vollständige JSON-Antwort liefert, erscheint der Text am Ende der Anfrage.

## Was vor einem Produktiveinsatz anders gelöst werden sollte

- **Daten außerhalb des Webroots:** Nicht allein auf `.htaccess` und korrekte Proxy-Regeln verlassen. Den Datenordner außerhalb der öffentlich ausgelieferten Pfade ablegen und App-Prozesse mit eigenen, minimalen Dateirechten betreiben.
- **Dateizugriffe und Skalierung:** `users.json` ist ein gemeinsamer Engpass. Für zuverlässige Schreibzugriffe sind eine stabile Sperrdatei, atomarer Austausch im selben Dateisystem und Wiederherstellung nach Teilfehlern nötig. Mehrere Server brauchen zusätzlich eine abgestimmte Speicherstrategie.
- **Schreibende Tools:** Die Datei des Eintrags und der Fortsetzungszustand des Chats werden getrennt gespeichert. Für einen Produktivbetrieb auch Prozessabbrüche zwischen beiden Schreibvorgängen durch transaktionale Speicherung oder idempotente Aufrufe absichern. Eine Löschung entfernt keine früheren Kopien in Chatverläufen.
- **Geteilte Chats:** Für die Seitenleiste liest der PoC die Chatdateien, statt einen separaten Teilnehmerindex zu pflegen. Live-Updates verwenden kurze, berechtigungsgeprüfte Abfragen; bei vielen gleichzeitigen Nutzern sollte das effizienter umgesetzt werden.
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
