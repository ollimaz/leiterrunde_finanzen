# Changelog

What is new for the people using this app. Older versions: https://github.com/ollimaz/leiterrunde_finanzen/releases

## 0.0.11 – 2026-12-25

### Changed

- **Fewer menu items:** Eight become four: Expenses, Incoming payments, Bank and books, Settings. People without rights for the treasury only see the expenses.
- **Bank details with the expenses:** The expenses page shows at the top which account your refunds go to, and lets you change it.
- **Bank and books:** Bank transactions and accounting books are two views of one page. “Fetch now” and “Import file” are right above them.
- **Settings in the app:** Bank accounts, the automatic fetch of bank statements and the expense categories are under “Settings”.
- Old links and bookmarks keep working.

## 0.0.10 – 2026-12-25

### New

- **Receipts for an event:** Upload several photos or PDFs at once and link them to an event. Together with the Events app 0.0.26 this also works right on the event page.
- **Who paid?** Each receipt says whether you paid it yourself, with the organization's card or in cash. Only what you paid yourself is listed for refund.
- **Find receipts faster:** The list of expenses can be filtered by event and by payment type.
- **Complete bank accounts:** Accounts now have an account holder, BIC and bank. The Events app uses them in its emails to families.

### Changed

- The IBAN of a bank account is checked when you save it, so typing errors are noticed right away.

### Fixed

- Installing the app on a completely new Nextcloud 29, 30, 31 or 32 works now. Until now it stopped with an error. Existing installations were not affected.
