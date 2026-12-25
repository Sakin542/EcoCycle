# Waste bank (STEP 19)

Residents earn money (Bangladeshi taka, **BDT**, ৳) for the recyclables a center accepts, see it in
their waste bank, and ask for a payout. Staff pay by hand: cash at a center, or a mobile wallet / bank
transfer sent outside the app. **The app never sends money** (online payments come in Step 51).

Contents: [Prices](#1-daily-material-prices) · [Deposits](#2-deposits) · [Points](#3-points) ·
[Balances and holds](#4-balance-hold-and-available) · [Corrections](#5-corrections-after-a-deposit) ·
[Adjustments and reversals](#6-admin-adjustments-reversals-and-freezing) · [Payouts](#7-payouts-redemptions) ·
[Statements](#8-monthly-statements-pdf) · [Full example](#9-a-full-example) · [Who can do what](#10-access) ·
[Commands and settings](#11-commands-settings-and-live-updates) · [Safety notes](#12-safety-notes)

All money is a **decimal string** with 2 decimals (`"40.31"`), worked out with PHP **bcmath**. No float
is ever used for money, in PHP or in JavaScript (the frontend only formats the strings).

---

## 1. Daily material prices

`material_prices`: a price per kg for a **category**, optionally one **item** (empty = every item of the
category), optionally one **center** (empty = every center), and a **grade** A, B or C. There is no
price for "rejected".

- A price runs from `starts_on` until the next price of the same scope starts. Adding a price closes the
  old one **the day before** (`ends_on`).
- Two active prices of one scope (category + item + center + grade) never overlap. MySQL lets empty
  (NULL) values repeat in a unique key, so `MaterialPriceService` checks this inside a transaction that
  locks the category row.
- A price that **paid a deposit** can never be changed or deleted. A **future** price that never paid
  anything can be cancelled; the previous price then runs on.
- A change of **more than 50 %** from the old price asks the admin to confirm (`409 requires_confirmation`).
- **Choosing the price** for a deposit line, first match wins:
  1. this item at this center
  2. this item at all centers
  3. this category at this center
  4. this category at all centers
- Admins add prices one by one or by **CSV** (`category, item, center_id, grade, price_per_kg, starts_on,
  note`): preview first with errors per line; saving stores **all lines or none**.
- Center managers **suggest** prices for their own center; an admin approves or rejects them.
- `waste_items.estimated_price` stays an indicative price on the waste guide and **never pays a deposit**.
  An admin can turn it once into **draft** prices (waiting for approval, the same value for A, B and C,
  to be checked first).
- Sample prices from the development seeder have `source = sample` and the note "Example price for
  development. Not a market price."; the pages show an **Example** tag.

The price page (`/dashboard/material-prices`) shows today's price by material and grade, the date it
last changed, up / down / same compared with yesterday, filters by material and center, a 30-day chart
(with a table view) and a calculator marked "Estimate. The final value depends on weight and grade at
the center."

## 2. Deposits

A deposit is made **once** for each completed recycling submission (Step 18), by `DepositService`:

- **Only** the accepted weight and the **final grade chosen by staff** count. Never the AI suggested
  grade, the resident's estimate or anything the resident typed.
- The price is the one valid on the day the center **received** the material, in **Asia/Dhaka** time:
  received at 23:30 on the 4th (Dhaka) uses the 4th's price; received at 00:10 on the 5th (Dhaka, which is
  still the 4th in UTC) uses the 5th's price.
- **Line value = accepted kg × price per kg, rounded half up to 2 decimals.** bcmath cuts decimals
  instead of rounding, so `Money::roundHalfUp()` adds half a paisa first: 1.33 kg × ৳7.75 = 10.3075 → **10.31**.
- **Deposit total = the sum of the rounded lines.**
- Rejected weight has **no value**; it is listed with its reason.
- Nothing accepted → the deposit is "not credited" and **no money entry** is written.
- A missing price → `pending_price`: no money at all (never 0, never a part); admins get a message.
  When a price for that date is added, the deposit is calculated again automatically.
- A total above **৳5,000** (setting) → `pending_review` until an admin credits or rejects it. Nobody
  approves a deposit on their own account.
- Credited → one `deposit` ledger entry linked to the deposit, one points award linked to the deposit.
- Statuses: `pending_price`, `pending_review`, `credited`, `rejected`, `reversed`.

**Once only.** The submission row is locked while the deposit is made, and
`waste_bank_deposits.recycling_submission_id`, `waste_bank_transactions (reference_type, reference_id,
transaction_type)` and `rewards (waste_bank_deposit_id, reward_type)` are UNIQUE. A retry, two workers at
the same moment or the event sent twice all end with one deposit, one entry and one award (tested with
two real PHP processes: `backend/tests/Concurrency/run-waste-bank-concurrency.sh`).

**How a deposit is triggered.** `RecyclingSubmissionCompleted` queues `CreateDepositJob` (default queue),
and `ecocycle:waste-bank-deposits` runs **hourly** to catch any submission without a deposit and to retry
deposits that wait for a price. Both only act on submissions **received on or after**
`WASTE_BANK_DEPOSITS_FROM`; while it is empty, automatic deposits are **off**, so old submissions are never
paid by surprise. Pickups and drop-offs work the same way. No other code pays for a collection (the old
development seeder's sample pickups, paid at a fixed ৳6.50/kg, stay as they are and are not paid again).

The deposit page (`/dashboard/waste-bank/deposits/{id}`, also linked from the completed submission) shows
kg × price = value for every material, rejected kg with the reason, the points and any corrections.

## 3. Points

Rule (`config/ecocycle.php` → `waste_bank.points`): **10 points per accepted kg × grade factor**
(A 1.2, B 1.0, C 0.5). All lines are added first, then the total is **rounded down** to a whole number.
A result of 0 gives no points entry. Points go through `RewardService::award` (type `recycling`, linked to
the deposit). Points are **not money** and cannot be changed into BDT.

Taking points back (corrections, reversed deposits) writes a `reversal` debit through
`RewardService::reverse`. "Earned" on the Rewards page and the level are **credits minus reversals**, so
they go down with a correction; spending points (Step 31) will never lower "earned".

## 4. Balance, hold and available

| Value | Meaning |
| --- | --- |
| `current_balance` | the sum of the ledger (`waste_bank_transactions`); cached on `waste_banks` |
| `held_balance` | open payout requests (pending or approved) |
| **available** | `current_balance − held_balance`; every spending check uses this |
| `total_deposited` | deposits and their corrections (a reversed deposit lowers it) |
| `total_redeemed` | paid payouts only |

- Every change goes through `WasteBankService`, with the account row locked; ledger rows are never
  changed or deleted (a mistake gets a new `reversal` or `adjustment` entry).
- An account that is **not active** (inactive, suspended) refuses every change.
- A **frozen** account (`frozen_at`) still receives deposits and corrections but **cannot pay out**.
- An entry can be **reversed once** (`reversed_transaction_id` is UNIQUE). A reversal undoes exactly what
  its entry did to the totals: a reversed deposit lowers `total_deposited` and never counts as redeemed.
  A reversal never makes the balance negative.
- `php artisan ecocycle:check-waste-bank` (daily, 03:30 Dhaka) compares balances, every `balance_after`,
  holds and totals with the ledger, credited deposits with their entries, and points with deposits. It
  **reports** differences to admins and the admin page and **never repairs** anything.

## 5. Corrections after a deposit

When an admin corrects a weight or grade of a completed submission (Step 18), the deposit follows:

- The difference is worked out at the deposit's **original date**: the line's own price if the grade did
  not change, otherwise the price of the new grade on that same day.
- **One** `adjustment` entry (`reference_type = correction`) for the money and **one** points entry, both
  linked to `waste_bank_corrections`. The original deposit entry is **never** changed.
- If the resident already **spent** the money (or the points), nothing is taken and the balance never
  goes negative: the correction **waits** in the admin's Corrections list. The admin either takes it once
  the money is there, or dismisses it (EcoCycle carries the loss); both are recorded.
- A deposit that was not paid yet (waiting for a price or a review) is simply calculated again.

## 6. Admin adjustments, reversals and freezing

- Credits, debits and reversals always need a **reason**. Above **৳1,000** (setting) a **second admin**
  approves. Nobody approves their own request, and nobody changes **their own** account.
- Admin credits and debits do not count as deposited or redeemed.
- Reversing a deposit marks it `reversed` and takes its points back if they are still there.
- Payout entries are not reversed (make a credit with the reason); corrections are changed by correcting
  the material again.
- Freezing pauses payouts (reason required); deposits keep arriving.
- Prices, approvals, payments, adjustments, reversals and freezing are all in the audit log.

## 7. Payouts (redemptions)

Methods: **cash at a recycling center**, **mobile wallet** (bKash, Nagad, Rocket, Upay) and **bank
transfer**. Wallet and bank payouts are sent by staff by hand outside the app and then recorded with a
reference number.

| Rule | Value (setting) |
| --- | --- |
| Minimum | ৳100 |
| Maximum per resident per day (Asia/Dhaka day) | ৳5,000 (pending, approved and paid count; cancelled, rejected and expired do not) |
| Open requests at a time | 1 |
| Approved but not paid | expires after 14 days (daily command) |
| Cash code | 6 digits, 48 hours, only its hash is stored, locked after 5 wrong tries |
| Two-person rule | above ৳1,000 the approver cannot be the payer |

- **Asking** needs a verified email and the **password typed again**. The account row is locked, the
  available amount checked, then `held_balance` goes up: two requests at once never spend the same money.
- **Paid**: in one transaction the hold goes down and **one** `withdrawal` entry is written.
- **Rejected, cancelled or expired**: only the hold goes down, **exactly once**. The ledger shows real
  payments only.
- The resident can cancel while it is pending.
- **Cash**: after approval the resident opens the payout and makes a code (it is shown only then; a new
  code replaces the old one and resets the tries). The center manager finds the payout by its code
  (RD-…), types the 6 digits and confirms the amount and the name.
- Staff never approve or pay their own request.
- **Receiver details** (wallet number, bank account) are encrypted in the database and never appear in
  logs, the audit log, notifications, exports or lists; pages show a masked form such as
  "bKash ••••5678". Admins open the full details one request at a time ("Show full details"), and every
  opening is written to the audit log.

## 8. Monthly statements (PDF)

- One statement per account and month (Asia/Dhaka months), on the **private** disk. Content: EcoCycle
  name and logo, the resident's name, account code, month, opening balance, every entry, total in, total
  out, closing balance, open payout requests on the last day, kg by material and grade, points, the
  creation date and page numbers.
- **Opening + in − out must equal the closing balance and match every `balance_after`.** If not, no PDF is
  made and admins are told (status `failed`; it is tried again next time).
- Made for last month on the **1st at 02:00** (Dhaka), one queued job per account with entries or a
  balance. Running it twice makes no second file. Residents can ask for a missing past month.
- Late corrections are entries of the month they are made in, so an old statement never changes.
- Only the owner and admins with `waste-bank.manage` download it (admin downloads are audited). No email
  attachment: the resident gets an in-app message with a link that needs login.
- PDF tool: **mPDF 8.3** (licence **GPL-2.0-only**). Bangla text uses **Lohit Bengali 2.91.5** (SIL OFL 1.1,
  `backend/resources/fonts`, from the Debian package `fonts-lohit-beng-bengali`), with OpenType shaping,
  so joined letters (যুক্তাক্ষর) and the **৳** sign print correctly; Latin text uses DejaVu Sans. Noto Sans
  Bengali (v2 and v3) could not be used: mPDF 8 does not read its lookup tables.

## 9. A full example

Prices valid on 4 January 2027 (all centers): plastic **B ৳7.75**, paper **C ৳12.00**.

Rahim drops off at Tejgaon on 4 January (Dhaka time). Staff weigh and grade:

| Material | Received | Accepted | Rejected | Final grade |
| --- | --- | --- | --- | --- |
| Plastic | 1.33 kg | 1.33 kg | 0 | B |
| Paper | 3.00 kg | 2.50 kg | 0.50 kg (dirty) | C |

Money:

```
plastic  1.33 × 7.75  = 10.3075 → 10.31   (rounded half up)
paper    2.50 × 12.00 = 30.00
total                 = 40.31             (sum of the rounded lines)
```

Points:

```
plastic  1.33 × 10 × 1.0 = 13.3
paper    2.50 × 10 × 0.5 = 12.5
sum                      = 25.8 → 25      (rounded down after adding)
```

Rahim's waste bank: **+৳40.31** (deposit WBD-…), **+25 points**.

Then:

1. **A correction up.** An admin finds the plastic was 3.00 kg grade A (A was ৳9.00 on 4 January):
   new line 27.00, so **+৳16.69** in one correction entry; points 3 × 10 × 1.2 = 36 + 12.5 = 48.5 → 48,
   so **+23 points**. The first deposit entry still says ৳40.31.
2. **A payout.** Rahim asks for **৳50.00** by bKash: available 57.00 → **7.00**, on hold **50.00**, balance
   still 57.00. An admin approves; a colleague records the transfer with its reference: hold 0, balance
   **7.00**, one withdrawal entry of ৳50.00.
3. **A correction down when the money is spent.** The paper turns out to be 0.50 kg: −24.00 would be
   needed but only 7.00 is available, so nothing is taken and the correction waits for an admin.
4. **January statement.** Opening 0.00 + in 57.00 (40.31 + 16.69) − out 50.00 = closing **7.00**, which
   equals the last entry's balance after.

## 10. Access

| Role | Permissions | What they can do |
| --- | --- | --- |
| Resident | `waste-bank.view-own`, `waste-bank.redeem` | Own account, history, CSV, deposits, payouts, statements |
| Center manager | `waste-bank.pay-cash`, `material-prices.suggest` | Pay approved cash payouts at their own centers; suggest prices for them |
| Admin | `waste-bank.manage`, `material-prices.manage` | Everything above for every account; prices, reviews, corrections, adjustments, freezing, check |
| Everyone signed in | (profile) | The price list, chart and calculator |

Another person's record answers **404**. The rules are enforced in the backend; the sidebar only hides
links.

## 11. Commands, settings and live updates

| Command | When | What |
| --- | --- | --- |
| `ecocycle:waste-bank-deposits` | hourly | missing deposits, deposits waiting for a price (needs `WASTE_BANK_DEPOSITS_FROM`) |
| `ecocycle:check-waste-bank` | daily 03:30 | compares balances, holds, totals and points with the ledger (report only) |
| `ecocycle:expire-waste-bank-redemptions` | daily 00:20 | approved payouts not paid in 14 days expire |
| `ecocycle:waste-bank-statements [--month=YYYY-MM]` | 1st, 02:00 | queues last month's statements |

Settings (`backend/.env`, defaults in `config/ecocycle.php` → `waste_bank`):
`WASTE_BANK_DEPOSITS_FROM` (empty = automatic deposits off), `WASTE_BANK_REVIEW_ABOVE` (5000.00),
`WASTE_BANK_SECOND_APPROVAL_ABOVE` (1000.00), `WASTE_BANK_REDEEM_MIN` (100.00),
`WASTE_BANK_REDEEM_MAX_PER_DAY` (5000.00), `WASTE_BANK_TWO_PERSON_ABOVE` (1000.00).

**Live:** every account, entry, deposit, correction, payout and statement change sends `record.changed`
(`waste-bank`, account id) to the owner (`users.{id}`), to admins (`live.waste-bank`) and, for cash
payouts, to the center's manager. Prices send `record.changed` (`material-prices`) to everyone signed in
(`live.material-prices`). Pages also refresh after the user's own actions, so they stay right if the
WebSocket server is down.

**Notifications** (in-app, each sent once): deposit credited, deposit waiting (price / review), correction,
payout approved, paid, rejected or expired, statement ready, plus admin messages (missing price, review,
waiting correction, second approval, check differences, price suggestion). **Email** only for a paid
payout, without receiver details.

## 12. Safety notes

- Automatic deposits do nothing until `WASTE_BANK_DEPOSITS_FROM` is set, and every waste bank command
  and listener does nothing until the Step 19 migrations have run.
- The development seeder adds example prices, one deposit and two payouts through the services, with
  fixed keys, so a container restart never adds money twice. It sends no messages.
- Rate limits: payout requests 5 a minute and 30 a day; cash codes 10 a minute; CSV, PDF and check runs
  6 a minute.
