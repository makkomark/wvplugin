# Membership popup

WitsValley › Settings › Popup. Off until you switch it on.

## Set it up
1. Upload the free book (PDF) and its cover to the Media Library, and pick them under **The free book**.
2. Check the words and the live preview (Visitors / Free members).
3. In Kit, create an automation: **tag `WV-FREE-BOOK` added** → send the book email, then your guide sequence.
4. Press **Preview on site** to try the saved version (only you see it), then switch **Show the popup** on and save.

## Who sees what
| Person | Sees |
| --- | --- |
| Visitor (not logged in) | The free-book offer: *Join free* (name, email, password), *Email only* (name and email), or *Button only* (no form, one button to the Membership page) |
| Logged-in free member | The upgrade popup (opens the pricing page on the chosen plan) |
| Paying member, staff without a membership | Nothing |

Never shown on the membership, dashboard, enterprise, pay-link, cart, checkout or account pages, or on paths you exclude.

## When it appears
Whichever comes first: seconds on the page, scroll depth, the mouse leaving the window (desktop only), or reaching a
members-only paywall (this one ignores the page-view minimum). At most once per visit; after someone closes it, it stays
hidden for the number of days you set. On phones it's a bottom sheet and the keyboard doesn't open by itself.

## What happens on sign-up
- **Join free:** a free membership is created and they're logged in. The popup shows a *Download your free book* button
  (when a book file is set) and *Go to my dashboard*. In Kit they get `WV-FREE` and `WV-FREE-BOOK`, even if
  "Add free members to Kit" is off, because they asked for the book.
- **Email only:** a Kit subscriber is created with `WV-LEAD` and `WV-FREE-BOOK`. No membership, so use `WV-LEAD` for a
  "become a member" follow-up. Needs Kit connected.
- **Button only:** the same book, words and points, with one button (default "Become a member & get the book") that opens
  the Membership page, optionally on one plan (**Plan to highlight**, e.g. `free`). They choose a plan and sign up there as
  usual. The link carries `wvm_ref=popup`, so that sign-up still counts as a popup sign-up and gets `WV-FREE-BOOK`.
  The book itself comes from Kit's email. A click also hides the popup for the "days after closing" setting.

## Results
Settings › Popup › Results: views, closes, sign-ups and conversion (sign-ups ÷ views) per version. In *Button only* mode the
sign-ups column also shows clicks (people who went to the Membership page). Plus **Later paid**:
popup sign-ups who have since bought a paid plan. With a second headline set, half of visitors see each; keep the winner
after a few hundred views each.
