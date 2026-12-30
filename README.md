# Content MCP für REDAXO

Mit diesem AddOn pflegt eine KI wie Claude die Inhalte einer REDAXO-Website. Du sagst im Chat, was sich ändern soll, zum Beispiel „Leg unter Produkte eine Seite für das neue Gerät an, Texte und Bild schicke ich dir“, und die KI setzt es mit den vorhandenen Modulen um.

Die Verbindung läuft über das [Model Context Protocol](https://modelcontextprotocol.io) (MCP). Es funktioniert mit jedem Programm, das einen MCP-Server per HTTP ansprechen und dabei einen festen Token mitschicken kann.

## Was die KI kann

- Seitenbaum, Seiten, Module und deren Einstellungen lesen
- Seiten anlegen, wenn du das in den Einstellungen erlaubst
- Änderungen an Online-Seiten erst an einer Vorschau-Kopie zeigen (nur wenn Seiten anlegen erlaubt ist)
- Blöcke anlegen, ändern, verschieben und löschen
- freigegebene Metafelder von Seiten lesen und ändern, zum Beispiel Datum oder Vorschaubild
- Datensätze aus freigegebenen YForm-Tabellen lesen, anlegen und ändern
- Bilder und PDF-Dateien in den Medienpool hochladen
- Seiten und Datensätze online oder offline schalten, wenn du das in den Einstellungen erlaubst
- jede ihrer Änderungen einzeln zurücknehmen

## Was sie nicht kann

- Module, Templates, CSS oder Skripte ändern
- JavaScript oder eingebettete fremde Seiten in Inhalte schreiben: Werte mit `<script>`, `<iframe>`, `<object>`, `<embed>`, Ereignis-Attributen wie `onclick` oder Adressen mit `javascript:` lehnt der Server ab, auch in Datentabellen. Was schon da ist, zum Beispiel ein im Backend eingebettetes Video, bleibt erhalten
- Seiten, Datensätze und Dateien löschen, die nicht über diesen Server angelegt wurden
- Kategorien anlegen oder löschen
- mehr als der REDAXO-Benutzer, unter dem sie arbeitet

Neue Seiten sind immer offline, auch Kopien.

## Voraussetzungen

- REDAXO ab 5.18, PHP ab 8.1
- Die Website muss für Chat-Programme im Netz per HTTPS erreichbar sein.
- Optional: YForm (ab 4.1) für Datentabellen, yrewrite, maintenance und cronjob

## Einrichten

1. AddOn installieren.
2. Für die KI am besten einen eigenen REDAXO-Benutzer anlegen, zum Beispiel „KI“. Im Backend ist dann zu sehen, was zuletzt die KI geändert hat.
3. Unter **Content MCP > Zugänge** für jede Person und jedes Programm einen Zugang anlegen. Der Token wird nur einmal angezeigt.
4. Unter **Content MCP > Einstellungen** festlegen, was erlaubt ist.
5. Die Adresse und den Token im Programm eintragen.

Die Adresse steht auf der Seite „Zugänge“. Mit yrewrite lautet sie `https://example.org/content-mcp`, sonst `https://example.org/index.php?content-mcp`.

### Claude

Im Chat einen eigenen Connector mit der Adresse anlegen und als Request-Header `Authorization: Bearer` den Token eintragen. Das geht schon im kostenlosen Tarif, dort mit einem eigenen Connector. Im Team-Konto legt ihn ein Owner an, alle Mitglieder arbeiten dann mit demselben Token.

Claude Code:

```bash
claude mcp add --transport http redaxo https://example.org/content-mcp --header "Authorization: Bearer DEIN-TOKEN"
```

### OpenCode

```json
{
  "mcp": {
    "servers": {
      "redaxo": {
        "type": "remote",
        "url": "https://example.org/content-mcp",
        "oauth": false,
        "headers": { "Authorization": "Bearer DEIN-TOKEN" }
      }
    }
  }
}
```

### Mistral Le Chat

Unter **Connectors** einen eigenen Connector mit der Adresse anlegen. Le Chat erkennt, dass der Server einen Bearer-Token erwartet; dort den Token eintragen. Das geht auch im kostenlosen Tarif.

### ChatGPT

Eigene MCP-Server gibt es laut OpenAI nur in den Tarifen Business und Enterprise/Edu, im Web und angelegt von Admins. Der normale Dialog zum Verbinden bietet nur OAuth an, das geht also noch nicht. Als eigenes Plugin angelegt lässt sich ein Bearer-Token eintragen.

### Andere Programme

Programme, die nur OAuth anbieten, werden noch nicht unterstützt.

### Der Token wird abgelehnt (401)

Manche Hoster geben den Header `Authorization` nicht an PHP weiter, zum Beispiel bei PHP über CGI oder FastCGI. Dann lehnt der Server auch einen richtigen Token ab, und in der Liste der Zugänge steht keine letzte Nutzung. Abhilfe schafft diese Regel in der `.htaccess`, direkt nach `RewriteEngine On`:

```apache
RewriteCond %{HTTP:Authorization} .
RewriteRule ^ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
```

Trage außerdem die Adresse ein, unter der die Website ohne Umleitung antwortet, also je nach Website mit oder ohne `www`. Beim Umleiten kann der Token verloren gehen.

## Zentraler Server

Arbeitet ein zentraler Server wie Pylon für mehrere Personen, lege für ihn einen eigenen Zugang mit der Art **„zentraler Server“** an. Er schickt im Header `X-Pylon-Actor` den Namen der Person mit (UTF-8, URL-kodiert). Verlauf und Protokoll nennen dann zum Beispiel „Kim (über Pylon)“. Bei allen anderen Zugängen bleibt der Header ohne Wirkung. Die Rechte sind für alle Personen dieselben: die des REDAXO-Benutzers, der beim Zugang eingestellt ist.

Unter **IP-Adressen** lässt sich ein Zugang auf den Server beschränken, der ihn benutzt. Ein gestohlener Token ist dann von anderswo wertlos. Geprüft wird die Adresse, von der die Verbindung kommt. Steht die Website hinter einem Proxy wie Cloudflare, ist das die Adresse des Proxys, wenn der Webserver sie nicht selbst umsetzt. Vorschau- und Upload-Links öffnen die Personen selbst, für sie gilt die Beschränkung nicht.

## Rechte

Ein Zugang arbeitet unter einem REDAXO-Benutzer, und dessen Rolle gilt wie im Backend: Kategorien, Sprachen, Module, Medienkategorien, YForm-Tabellen und die Rechte zum Anlegen, Löschen, Verschieben und Veröffentlichen. Auch die Modulzuordnung im Template gilt: Blöcke entstehen nur in Inhaltsbereichen, die das Template hat, und nur mit Modulen, die es dort zulässt. Den Quelltext der Module sieht die KI wie im Backend nur bei Administratoren. Wird der Benutzer gesperrt oder gelöscht, gilt auch der Zugang nicht mehr.

Zusätzlich gelten die Einstellungen des AddOns. Sie begrenzen alle Zugänge, auch die von Administratoren.

Ein Zugang **ohne Benutzer kann nur lesen**, sieht aber alle Seiten (auch offline), den Quelltext der nicht gesperrten Module und alle freigegebenen Tabellen. Gib einen solchen Token nicht an Außenstehende.

**Wichtig:** Was die KI liest, geht an den Anbieter des Programms, mit dem du arbeitest. Gib keine Tabellen mit personenbezogenen Daten frei.

## Nur Texte ändern

Unter **Einstellungen > Umfang der Bearbeitung** lässt sich die KI auf vorhandene Texte in Blöcken beschränken. Sie kann dann weiterhin alles lesen, eigene Textänderungen zurücknehmen und Vorschau-Links nennen. Gesperrt sind Auswahlfelder, Bilder, Dateien und Links, das Anlegen, Verschieben und Löschen von Blöcken, Einträge in wiederholbaren Listen, Seiten, Status, Uploads und Änderungen in Datentabellen. Leere Felder bleiben leer.

In Fließtexten darf sie Absätze, Umbrüche, fett, kursiv und Listen setzen. Überschriften, Links, Bilder, Tabellen und Klassen im HTML müssen gleich bleiben, nur der Text darin darf sich ändern.

Was ein Textfeld ist, liest das AddOn aus der Eingabemaske des Moduls. Adressen und Dateinamen in Textfeldern erkennt es und sperrt sie. Andere technische Angaben in normalen Textfeldern, etwa eine CSS-Klasse oder ein Sprungziel, hält es für Text.

## Online-Inhalte

Steht **Einstellungen > Online-Inhalte ändern** auf „nein“, ändert die KI nur, was offline ist. Das gilt für Seiten und für Datensätze. Ein Datensatz ist offline, solange sein Sichtbarkeitsfeld den Wert aus der Vorgabe `feld=wert` hat (siehe Datentabellen). Hat eine Tabelle keine Vorgabe, gilt jeder vorhandene Datensatz als online.

## Metafelder

Unter **Einstellungen > Freigegebene Metafelder** legst du fest, welche Metafelder von Seiten (`art_…`) die KI sieht und ändern darf. Ohne Auswahl sind es keine. Wie im Backend gelten Beschränkungen eines Feldes auf Kategorien, Templates und Rechte. Metafelder von Kategorien und Medien sind nicht dabei.

## Datentabellen

In den Einstellungen steht pro Zeile eine YForm-Tabelle. Dahinter kann `feld=wert` stehen:

```
rex_news status=0
rex_products status=H
```

Neue Datensätze bekommen diesen Wert und sind damit zunächst nicht sichtbar. Ändern lässt sich das Feld nur, wenn „Status schalten“ erlaubt ist.

## Dateien hochladen

Die KI bekommt eine Adresse, die 30 Minuten gilt. Entweder lädt sie die Datei selbst dorthin, oder du öffnest den Link und wählst die Dateien aus. Erlaubt sind JPG, PNG, GIF, WebP, AVIF und PDF bis 20 MB. Sie landen in der Medienkategorie „KI-Uploads“. Darf der Benutzer nicht auf alle Medienkategorien zugreifen, lege sie vorher an und gib sie ihm in seiner Rolle frei.

Damit der Claude-Chat selbst hochladen kann, muss die Domain der Website dort für den Netzwerkzugriff freigegeben sein (Einstellungen > Funktionen, im Team-Konto durch den Owner). Sonst bleibt der Weg über den Link.

## Vorschau

Nach jeder Änderung nennt die KI einen Vorschau-Link. Sperrt das AddOn maintenance die Website, gilt der Link 24 Stunden und lässt den Besucher durch die Sperre, sofern dort ein Secret eingestellt ist. Er sieht damit in dieser Sitzung die ganze gesperrte Website.

Zeigt dein Template Offline-Seiten nur mit einem bestimmten Parameter an, trage ihn unter „Parameter für Vorschau-Links“ ein.

## Verlauf

Jede Änderung wird mit dem Stand davor und danach gespeichert, unabhängig von der History in Struktur und YForm. Die KI kann sie einzeln zurücknehmen. Wurde an derselben Stelle weitergearbeitet, fragt sie nach. Gelöschte Seiten und Datensätze kommen mit derselben ID zurück, Dateien nicht.

Damit die Tabelle nicht endlos wächst, gibt es den Cronjob-Typ **„Content MCP: Verlauf aufräumen“**. Ein Cronjob wird nicht automatisch angelegt.

## Unterschied zu AI Platform

[AI Platform](https://github.com/FriendsOfREDAXO/ai_platform) bringt ebenfalls einen MCP-Server mit. Er stellt Werkzeuge bereit, die ein Projekt selbst festlegt; Änderungswünsche reichen Agenten dort über eine REST-API ein, und ein Redakteur gibt sie frei. Dieses AddOn ändert Inhalte direkt und macht sie zurücknehmbar. Beide nutzen verschiedene Adressen.

## Lizenz

MIT, siehe [LICENSE](LICENSE).
