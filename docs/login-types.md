# Login types: Teacher, Kitchen, Chores, Director

*Added 11 Dec 2026.*

The director chooses what each staff account signs in as. The choice is made on
the **Teachers form** (Staff → **+ Add staff**, or editing a teacher) and on the
**Staff page → Details tab**.

| Login type | Lands on | Can open | Notes |
|---|---|---|---|
| **Teacher** | Dashboard | Everything a teacher could open before | Unchanged. Every existing account is a Teacher. |
| **Kitchen** | Kitchen list | Kitchen list (allergies and medical alerts for **every** room), plus their own account pages | Off the room schedule. |
| **Chores** | Chores | The chores checklist, plus their own account pages | Off the room schedule. |
| **Director** | Dashboard | Everything: it is a full admin account | Only the director can choose it (see below). |

A Kitchen or Chores login always keeps **their own account pages**: My Schedule,
Time Clock, My Leave, Profile and Change password.

## Workflow

### 1. Director: set up the chores list (once)

1. Sidebar → **Staff** section → **Chores**.
2. Type a job (e.g. *Mop the kitchen floor*). Optionally add where it is
   (*Kitchen*). Click **Add chore**.
3. Repeat for every daily job. **Remove** takes a job off the list. The days it
   was already done stay on the record.

### 2. Director: give someone a login type

**A new person:** Staff → **+ Add staff** → fill in the name, email and password
→ **Login type** → *Kitchen* / *Chores* / *Teacher* / *Director* → Save.

**Someone already on staff:** Staff → click their name → **Details** tab →
**Employment** → **Login type** → Save.

### 3. Kitchen staff, each day

1. Sign in. They are clocked in automatically (if the time clock is on) and
   land on the Time Clock, then the **Kitchen list**.
2. The Kitchen list shows every room's children with an allergy or medical
   alert, severe first. **Print** prints it.
3. Their menu shows only: Kitchen list, My Schedule, Time Clock, My Leave.

### 4. Chores staff, each day

1. Sign in, and they land on **Chores**.
2. Tap the box beside a job when it is done. It turns green and shows
   *Done by Name at 10:42 AM*. Tap again to undo a mistake.
3. The director can open **Chores** at any time to see what is done today, or
   pick an earlier date to look back (read-only).

### 5. Promoting a teacher to Director

Choosing **Director** turns the account into an **admin** with the job
*Director*. From then on they appear on the Staff page as an admin, not on the
Teachers list.

> ⚠️ In this app a Director is treated as the **owner** (`User::isOwner()`):
> they can open **Settings** and hand out Director logins themselves. Pay access
> is still separate (granted on the Staff page). Only give Director to someone
> who should have that.

Who may choose Director: only the owner/director. An office admin (job
*Administrator*) is not offered it, and the server refuses it if it is sent
anyway.

Going back: the Login type picker changes **teacher accounts only**. Turning a
Director back into a teacher is not on any screen yet. That has to be done in
the database for now.

## How it works (for developers)

- `users.login_type`: `null` (Teacher), `kitchen` or `chores`. A Director is
  `role = admin` + `job_role = Director`, with no login_type.
- `App\Services\LoginTypes::apply()` is the single place a type is applied,
  from `TeacherController` and `StaffController::update`.
- `App\Http\Middleware\LimitLoginType` is appended to the `web` group. For a
  Kitchen/Chores login, every route that needs `auth` is refused (403) unless
  it is on the allow-list in that file. `/dashboard` redirects to their own
  page. It is an **allow-list on purpose**: a page added later stays closed to
  them until someone adds it there.
- `User::isOffSchedule()` is true for Kitchen and Chores logins, so the
  schedule generator never counts them in a room's ratio.
- Chores: tables `chores` (the list; `active = false` when removed) and
  `chore_checks` (one per chore per day: who, when). `ChoreController`.
  Writing the list (`chores.store`, `chores.destroy`) is admin-only; reading
  and ticking is open to staff.

**Adding a page a Kitchen or Chores login should reach:** add its route name to
`ALWAYS` (all narrowed logins) or `PAGES['kitchen'|'chores']` in
`LimitLoginType`, add a sidebar link in the `isLimitedLogin()` block of
`layouts/sidebar.blade.php`, and add a test in `LoginTypesTest`.

**Adding a new login type (e.g. "Front desk"):**
1. Add it to `User::LOGIN_TYPES` and `User::LIMITED_LOGIN_TYPES`.
2. Give it a home in `User::homeRoute()` and pages in `LimitLoginType::PAGES`.
3. Add its sidebar block.
4. Add tests for where it lands, what it can open, and what it cannot.

## Testing

### Automated

```
php artisan test tests/Feature/LoginTypesTest.php
```

22 tests cover: choosing each type on both forms; Director only by the owner
(and refused for an office admin, with nothing saved); a teacher cannot change
their own type; Kitchen and Chores land on their page; the Kitchen list
reads every room; both are refused the register, the door, children,
messages, schedule, calendar, floor plan and comments; they keep their own
account pages; the menu shows only their links; ticking and unticking a chore
records who; the director sees who did what and can look back at a day,
read-only; only the office writes the list; a removed chore cannot be
ticked; ordinary teachers are untouched; the public kiosks still work.

### By hand (staging, before live)

Deploy first: `php artisan migrate` (adds `users.login_type`, `chores` and
`chore_checks`). Then purge the LiteSpeed cache if pages look stale.

Make the three test accounts (re-run it to reset them, e.g. after promoting
Tess to Director). All three use the password `AngelNest-Test-2026`:

```
php artisan db:seed --class=LoginTypesDemoSeeder --force
```

| Account | Email | Type |
|---|---|---|
| Kitchen Kim (test) | kitchen.test@angelnest.test | Kitchen |
| Chores Charlie (test) | chores.test@angelnest.test | Chores |
| Teacher Tess (test) | teacher.test@angelnest.test | Teacher |

Use your own director account for the Director steps, and a private window
for each account.

**Director**
- [ ] Staff → + Add staff: **Login type** lists Teacher, Kitchen, Chores, Director.
- [ ] Sidebar shows **Chores** under Staff. Add 3 chores, then remove one.
- [ ] Make test account A *Kitchen* and B *Chores* (Details tab). The footer
      under their name will read *Kitchen* / *Chores* when they sign in.

**Kitchen (account A)**
- [ ] Sign in → lands on the Time Clock (clocked in) or the Kitchen list.
- [ ] Kitchen list shows alerts from **every** room.
- [ ] Menu: only Kitchen list, My Schedule, Time Clock, My Leave.
- [ ] Type `/children`, `/check-in`, `/attendance`, `/messages`, `/chores` in
      the address bar → each shows **403**.
- [ ] Clicking the AngelNest logo returns to the Kitchen list.

**Chores (account B)**
- [ ] Sign in → lands on Chores.
- [ ] Tick a chore: it turns green, *Done by B at …*. Tick again: undone.
- [ ] `/kitchen-list`, `/children` → **403**.
- [ ] No **Add chore** form and no **Remove** buttons.

**Director again**
- [ ] Chores shows B's tick with name and time.
- [ ] Pick yesterday's date: read-only, no tick boxes.
- [ ] Switch A back to *Teacher*: A signs in to the normal dashboard again.

**Office admin (job Administrator), if you have one**
- [ ] The Login type list has **no** Director option.
