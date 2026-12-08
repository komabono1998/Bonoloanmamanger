# Setting up your organisation (no technical knowledge needed)

Loan Bridge gives every organisation its own private space: its own people, offices, roles, loan process and approval rules. Nobody from another organisation can
see your data. This guide takes you from "new account" to "ready for the first loan". The **Setup guide** page inside the system (Administration → Setup Guide)
follows the same steps and ticks each one for you.

**Your data is yours alone.** Each organisation has its own database, users, roles, loan products, settings, uploaded files, backups, e-mail and SMS set-up. Staff of one organisation can never see or open another's records, and a sign-in works only in the organisation it was made in. The people who run the server (the system operator) look after the machine itself: where backup folders are, and the technical error log.

## 1. Create your organisation (about 3 minutes)

1. Open the sign-in page and choose **Set up a new organisation** (or ask your provider to create it for you).
2. Enter your organisation name, your first office, and the person who will administer the system (that is you).
3. The system shows your **organisation code**, for example `ABC-7KQ3`. **Write it down.** Everyone in your organisation types it on the sign-in page, then their own
   username and password. You can see it again at any time in the menu under *Organisation code*.

## SACCO or microfinance

Choose the **type of institution** when you create your organisation (or later under Settings → Institution profile).

A **SACCO** additionally gets:
- **Members** instead of clients on the screens.
- **Its own modules**: Members, Savings & Shares, Member Loans, Loan Repayments, then Cash & Accounting, Reports and Administration. Each has its own dashboard, and Administration → Module Access decides which roles see which.
- **Savings & Shares**: deposits, withdrawals, share purchases and refunds, each member's statement, and totals. Cash goes through the cashier's open till; mobile money and bank need a reference.
- **Lending rules** under Settings → SACCO savings & lending: borrow up to so many times savings (and shares), minimum shares, months of membership, minimum balance, and holding back the savings that secure a loan.
- **Balances brought forward**: a supervisor enters each member's savings and shares from the old books. Enter the SACCO's cash and bank opening balances as well, so the books agree.

Who can do what: Cashiers record transactions; Branch Managers and Finance Officers reverse them (never their own) and enter balances brought forward.

Not included yet: interest on savings, dividends on shares, and savings reports in the Report Centre.

## 2. Make it yours

| Step | Where | What to do |
|---|---|---|
| Profile and logo | Settings → Institution profile | Name, address, phone, currency, financial year, receipt heading, logo |
| Offices | Administration → Branches | One for every place that serves clients. Each has its own cash, business day and approvers |
| Loan products and terms | Loan Products, Settings → Lending | Interest, period, fees, penalties, repayment frequency |

## 3. Roles: who can do what

*Administration → Roles & Access*. A **role** is a set of things a person may do. Seven standard roles are ready (Loan Officer, Finance Officer, Branch Manager,
COO, Finance Manager, Cashier, Auditor). You can:

* **change** a standard role (tick or untick what it may do, in plain words);
* **add your own role**: "New role", give it a name, start from a similar role (it copies the permissions) or start empty. Examples: *Field Agent*,
  *Credit Committee*, *Regional Manager*, *Accountant*;
* **remove** a role you added, once nobody holds it.

Then **add your people** (Administration → Users & Access): a name, a role and the offices they work in. People who see every office (for example head office) do not
need an office assigned.

## 4. How a loan moves (the process flow)

*Administration → Loan Process Roles*. Every loan passes the same steps: register the client, capture guarantors and security, prepare the application, assess,
verify documents, approve, authorise, release the money. The table shows each role and ticks the steps it carries.

* **Quick start:** on the Setup guide choose *Two roles* (a loan officer prepares, a manager verifies, approves and releases: best for a small team) or
  *Separated duties* (officer, finance, cashier and manager: best when you have finance staff).
* **Fine-tune:** tick or untick any step for any role, including roles you added.
* Whichever you choose, **nobody can approve, authorise, verify or reconcile their own work.**
* *Settings → Loan workflow* decides what must be in place before a loan can move on (documents, guarantors, assessment).

## 5. Approval rights: who approves what, up to how much, in which office

*Administration → Approval Rights*. Four things, top to bottom:

1. **Levels.** Use two levels (a first approver, then someone senior) or three (add a middle level). Give the levels your own names, for example
   *Branch Manager → Regional Manager → Head Office*.
2. **Who holds each level.** Pick a level for each role. Everyone in that role approves at that level in the offices they work in.
3. **How much each level may approve.** For each kind of approval (loan, disbursement, expense, waiver, payment reversal, cash transfer, End-of-Day cash variance) type
   the most the level may approve. **Anything above goes up to the next level automatically.** Fill the *Everywhere* column, and give an office its own number if that
   office should differ. Leave a box empty for "no limit at this level".
4. **Who approves in each office.** A table shows the people at each level in every office, and warns where **nobody** is yet.

> The system never invents an amount. Until you set a limit, the first level may approve anything: set your limits before real loans are approved.

## 6. Money and the first day

* Enter what each till, safe, bank and mobile-money account holds today (*Cash book → Other receipts*, as opening balances).
* *Cash & End of Day → Start business day*. From now on the cashier opens a till each day and the administrator runs End of Day each evening.

## 7. Keep it safe

* **Multi-factor sign-in** for administrators and managers (Settings → Security & recovery).
* **Backups:** the system makes them itself; check *Backup & Recovery*, press **Verify** and **Test restore** once, and keep a copy somewhere else.
* **Email** (Settings → Email) so people can reset their own passwords.
* Share the **organisation code** only with your own staff.

## 8. A day in the life

| Who | Does |
|---|---|
| Loan officer | Registers the client, adds guarantors and security, prepares and submits the application |
| Approver(s) | Open *My Approvals*: approve, reject, return, or escalate. Large amounts go up a level by themselves |
| Cashier | Opens a till, records repayments, releases approved loans, counts the till at the end |
| Finance / manager | Reconcile the tills, review exceptions |
| Administrator | Runs End of Day (after a backup); the date moves on |

If something is unclear, every screen has a short explanation at the top, and nothing is ever deleted: corrections are reversals and adjustments that stay in the audit trail.
