# Changelog

## 1.5.0

- Vorschau-Kopie (`create_preview_copy`): Von einer Online-Seite entsteht eine Offline-Kopie mit allen Blöcken und Metafeldern in allen Sprachen, um eine Änderung zu zeigen, bevor sie am Original gemacht wird. Die Kopie lässt sich über den Server nicht online stellen und wie eine über den Server angelegte Seite löschen. Gibt es nur, wenn „Neue Seiten anlegen“ erlaubt ist; der REDAXO-Benutzer braucht das Recht „Artikel kopieren“. Ein allgemeines Kopieren von Seiten ist das nicht.
- Neue Regel für die KI: Änderungen an Online-Seiten erst an einer Offline-Kopie zeigen. Steht „Online-Inhalte ändern“ auf „nein“, ist das der einzige Weg, und der freigegebene Stand wird im Backend übernommen. Steht es auf „ja“, arbeitet die KI ebenfalls erst an der Kopie und zieht die Änderungen nach der Freigabe am Original nach; nur kleine Textkorrekturen macht sie direkt.

Fehler behoben:

- Löschen kann der Server nur noch Seiten, die er wirklich selbst angelegt hat. REDAXO vergibt die ID einer gelöschten Seite neu; eine später im Backend angelegte Seite mit derselben ID galt bisher als „über den Server angelegt“. Geprüft wird jetzt zusätzlich das Anlagedatum.

## 1.4.1

Fehler behoben:

- Namen von Tabellen und Feldern sowie Auswahlwerte und Hinweise erscheinen übersetzt, auch wenn vor `translate:` noch etwas steht, zum Beispiel ein Emoji.

## 1.4.0

- Metafelder von Seiten lesen und ändern. Welche, legt die neue Einstellung „Freigegebene Metafelder“ fest; ohne Auswahl keine.
- Die Einstellung „Online-Seiten ändern“ heißt jetzt „Online-Inhalte ändern“ und gilt auch für Datensätze. **Steht sie auf „nein“, kann die KI Datensätze, die online sind, nicht mehr ändern.** Bei Tabellen ohne Vorgabe `feld=wert` gilt das für alle vorhandenen Datensätze.

Fehler behoben:

- Neue Seiten bekommen das Template ihrer Kategorie, sonst das Standard-Template. Bisher war es das erste zugelassene.
- Blöcke aus Modulen, bei denen nichts einzugeben ist, lassen sich anlegen.

## 1.3.0

- Neue Art von Zugang für einen zentralen Server wie Pylon, der für mehrere Personen arbeitet: Verlauf und Protokoll nennen die Person, für die er eine Änderung macht.
- Zugänge lassen sich auf IP-Adressen beschränken. Abgewiesene Aufrufe stehen im Protokoll.
- Der Token lässt sich nach dem Anlegen per Knopf in die Zwischenablage kopieren.

## 1.2.0

Neue Einstellung „Umfang der Bearbeitung“: Mit „nur vorhandene Texte in Blöcken“ ändert die KI nur Texte, die es schon gibt. Alles andere bleibt gesperrt.

Fehler behoben: Ein Feld, in dem schon ein eingebettetes Video oder ein Skript steht, ließ sich nicht mehr ändern. Abgelehnt wird jetzt nur, was neu dazukommt.

## 1.1.0

Werte mit JavaScript oder eingebetteten fremden Seiten (`<script>`, `<iframe>`, Ereignis-Attribute, `javascript:`-Adressen) lehnt der Server ab, bei Blöcken und Datensätzen.

## 1.0.0

Erste öffentliche Fassung.
