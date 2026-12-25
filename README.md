# Leiterrunde: Finanzen

**Die Kasse eurer Leiterrunde in Nextcloud:** Belege einreichen und erstatten, Teilnahmebeiträge verfolgen und Bankumsätze zuordnen.

*English: finances for a youth leader team in Nextcloud, with expenses, expected payments and bank accounts. The interface is available in German and English.*

[Im Nextcloud App Store](https://apps.nextcloud.com/apps/leiterrunde_finanzen) · [Alle Versionen](https://github.com/ollimaz/leiterrunde_finanzen/releases) · [Änderungen](CHANGELOG.de.md) · [Fehler melden](https://github.com/ollimaz/leiterrunde_finanzen/issues)

![Auslagen mit Belegen, Prüfstand und Erstattung](.github/screenshots/auslagen.png)

## Was die App kann

- **Auslagen:** Foto oder PDF vom Beleg hochladen, fertig. Die Kasse prüft, genehmigt und erstattet. Mehrere Belege auf einmal gehen auch.
- **Wer hat bezahlt?** Bei jedem Beleg steht, ob jemand selbst bezahlt hat, die Karte der Organisation benutzt wurde oder Bargeld. So ist klar, was noch zu erstatten ist.
- **Belege je Veranstaltung:** Das Team ordnet Belege einer Freizeit oder Aktion zu, auf Wunsch direkt auf deren Seite in der App Veranstaltungen.
- **Zahlungseingänge:** Teilnahmebeiträge und Zuschüsse, die ihr noch erwartet, mit Fälligkeit und Erinnerung.
- **Bank und Bücher:** Umsätze als CSV- oder camt-Datei importieren oder Kontoauszüge automatisch aus einem Postfach abholen. Passende Überweisungen werden den offenen Beiträgen zugeordnet.
- **Bankkonten:** mehrere Konten mit Kontoinhaber und IBAN. Die App Veranstaltungen verwendet sie in E-Mails an Familien.

Wer keine Rechte für die Kasse hat, sieht nur die eigenen Auslagen.

![Offene und bezahlte Zahlungseingänge](.github/screenshots/zahlungseingaenge.png)

![Bankumsätze zuordnen](.github/screenshots/bankumsaetze.png)

## Die Apps der Leiterrunde

| App | Wofür |
|---|---|
| [Leiterrunde](https://github.com/ollimaz/leiterrunde) | Personen, Rollen und Rechte, Dokumente. Grundlage für alle anderen Apps |
| [Veranstaltungen](https://github.com/ollimaz/leiterrunde_veranstaltungen) | Freizeiten und Aktionen mit Anmeldungen, Familien, Nachrichten und Kiosk |
| [Finanzen](https://github.com/ollimaz/leiterrunde_finanzen) | Auslagen, Zahlungseingänge, Bankkonten |
| [Schulungen](https://github.com/ollimaz/leiterrunde_schulungen) | Nachweise, Führungszeugnisse, Erinnerungen |
| [Messdienerplan](https://github.com/ollimaz/leiterrunde_messdienerplan) | Dienstplan mit Abfrage und automatischer Einteilung |
| [Leiterrunde Anmeldung](https://github.com/ollimaz/leiterrunde-anmeldung) | WordPress-Plugin: Anmeldung auf eurer Website |

## Installation

Ihr braucht Nextcloud 29 bis 36 und zuerst die App [Leiterrunde](https://github.com/ollimaz/leiterrunde).

1. In Nextcloud als Administrator „Apps“ öffnen und nach „Leiterrunde“ suchen.
2. Zuerst „Leiterrunde“ installieren, dann „Finanzen“.
3. Rechte prüfen: Verwaltungseinstellungen, „Leiterrunde“, „Rollen & Berechtigungen“.
4. In der App unter „Einstellungen“ die Bankkonten und Kategorien anlegen.
5. Optional: dort das Postfach eintragen, in dem Auszüge der Bank ankommen.

## For developers

This part is in English, like the source code.

### Install from source

```bash
cd /path/to/nextcloud/apps
git clone https://github.com/ollimaz/leiterrunde.git
git clone https://github.com/ollimaz/leiterrunde_finanzen.git
occ app:enable leiterrunde
occ app:enable leiterrunde_finanzen
```

The FPDF and FPDI libraries are not in the repository. When you install from source, run `composer install --no-dev` in the app folder; releases already contain them.

Registrations from the website use the payment reference `EVT<event_id>-REG<registration_id>`. `ObligationCheckJob` sends reminders, `ImapPollJob` reads the mailbox.

### API

Base path `/apps/leiterrunde_finanzen/api` — authentication as in the core
app (session + `requesttoken`, or HTTP Basic + `OCS-APIRequest: true`).

| Verb | Paths |
|---|---|
| GET | `/accounts`, `/accounts/parsers`, `/transactions`, `/transactions/{id}`, `/obligations`, `/obligations/{id}`, `/expenses`, `/expenses/categories`, `/expenses/{id}`, `/expenses/{id}/file`, `/settings` |
| POST | `/accounts`, `/transactions/import`, `/transactions/{id}/assign`, `/obligations`, `/expenses`, `/expenses/{id}/approve`, `/expenses/{id}/reject`, `/expenses/{id}/pay`, `/imap/poll`, `/imap/test` |
| PUT | `/accounts/{id}`, `/obligations/{id}`, `/settings` |
| DELETE | `/accounts/{id}`, `/obligations/{id}`, `/expenses/{id}` |

### Localization

Source strings are English; the maintained translation is German (informal
"du"). Only `l10n/de.json` is maintained — the generated `de.js`,
`de_DE.json` and `de_DE.js` are built with
[`l10n-tools`](https://github.com/ollimaz/leiterrunde/tree/main/l10n-tools)
from the core app.

### Development

```bash
cd tests && phpunit -c phpunit.xml
```

## Lizenz

[AGPL-3.0-or-later](LICENSE)
