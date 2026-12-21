# Changelog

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
