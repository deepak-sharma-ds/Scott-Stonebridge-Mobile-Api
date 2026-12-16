# Scott Stonebridge Admin User Guide
## Managing Your Availability and Appointment Bookings (2-Way Google Calendar)

---

## 1. What is this?

This feature lets customers book a call with you from your website, and keeps those bookings **in step with your Google Calendar, both ways**:

- **Website to Google Calendar.** When a customer books a time, it appears on your Google Calendar automatically, with a Google Meet video link.
- **Google Calendar to Website.** If you book, move or delete a meeting directly in your Google Calendar (on your phone or computer), the website updates itself. A time you have filled is no longer offered to customers, and a time you free up is offered again.

You will normally do three things:

1. **Decide when you are available** (Availability Templates, Generate Slots and the Availability Calendar).
2. **See and manage bookings** (Scheduled Meetings).
3. **Use your Google Calendar** as you always do. The website keeps up.

---

## 2. Key words used in this guide

| Word | What it means |
|---|---|
| **Slot** | One bookable time window, e.g. 11:00 to 11:30. A slot can hold only one booking. |
| **Template** | Your normal weekly pattern, e.g. "every Tuesday I am free 11:00 to 12:30". |
| **Generate** | Turning your weekly template into real slots on real dates. |
| **Available Slots calendar** | A second calendar inside your Google Calendar called **Stonebridge - Available Slots**. Each open slot shows there as a green **Available (11:00 - 11:30)** entry. |
| **Your main calendar** | Your normal Google Calendar. Confirmed customer meetings appear here, with the Google Meet link. |

---

## 3. The big picture

```mermaid
flowchart LR
    A["You set your weekly pattern<br/>(Availability Templates)"] --> B["Generate slots<br/>for the dates you choose"]
    B --> C["Customers see open times<br/>on your website"]
    B --> D["Green 'Available' entries appear<br/>in Google Calendar"]
    C --> E["Customer books"]
    E --> F["Meeting appears on your main calendar<br/>with a Google Meet link"]
    E --> G["Green entry disappears<br/>so no one else can take it"]
    H["You book, move or delete a meeting<br/>in Google Calendar"] --> I["The website updates automatically"]
```

Your admin menu has everything under **Calendar & Bookings**:

- **Availability Templates**: your weekly pattern.
- **Availability Calendar**: see and change slots on specific dates.
- **Scheduled Meetings**: the list of bookings.

---

## 4. Setting your weekly pattern (Availability Templates)

Go to **Calendar & Bookings > Availability Templates**.

![Availability Templates overview](screenshots/booking-01-templates-overview.jpg)

This page shows each day of the week and how many slots it has. Click a day to see its times. In the example, Monday has four evening slots, and Saturday and Sunday have none.

### Changing the pattern

1. Click **Edit Templates**.
2. For each day you can:
   - change a start or end time;
   - click **+ Add Slot** to add another time;
   - click the red **×** to remove a time.
3. Click **Save Templates** at the bottom of the page when you are done.

![Editing the weekly templates](screenshots/booking-02-templates-edit.jpg)

> **Important:** Changing the template does **not** change slots that already exist. It only affects slots you generate afterwards (next section).

---

## 5. Creating real slots for real dates (Generate Slots)

Slots only show on your website and in Google Calendar **after you generate them**. Do this regularly, for example once a month.

1. Go to **Availability Templates** and click the green **Generate Slots** button.
2. Choose a **Generation Mode**:

   | Mode | Use it when |
   |---|---|
   | **Current Week** | You only want this week. |
   | **Week of Month** | You want one specific week. Choose the month, year and week number. |
   | **Entire Month** | You want a whole month. Choose the month and year. |
   | **Custom Date Range** | You want your own start and end dates. |

3. Click **Generate Slots**.

![Generate Slots page](screenshots/booking-03-generate-slots.jpg)

You will see a message such as *"Created: 40 | Skipped holidays: 1 | Skipped booked: 0"*. This means:

- **UK bank holidays are skipped automatically**, so no slots are created on those days.
- **Days that already have a booking are left alone**, so nothing you have already sold is disturbed.

---

## 6. Seeing and adjusting your availability (Availability Calendar)

Go to **Calendar & Bookings > Availability Calendar**.

![Availability Calendar, month view](screenshots/booking-04-calendar-month.jpg)

- Each purple bar shows how many open slots that day has (e.g. **12 slots**).
- Use the arrows to move between months and **today** to jump back.
- Switch between **month** and **week** with the buttons at the top right.
- The green label at the top right (**Google Sub-Calendar: Connected**) tells you the link to Google is working.

![Availability Calendar, week view](screenshots/booking-05-calendar-week.jpg)

### Changing a single day

Click any date (or its purple bar). A panel slides in from the right.

![Day panel with existing slots](screenshots/booking-06-day-panel.jpg)

In this panel you can:

- **Remove one slot:** click the red **×** next to it.
- **Add a slot:** scroll down to **Add New Slot**, choose a start and end time, then click **Add**.
- **Save Changes:** click the green button to apply your edits.
- **Clear All Slots:** click the red button to remove every open slot for that day.

![Adding a new slot](screenshots/booking-07-day-panel-add-slot.jpg)

> **A booked slot cannot be removed.** If a slot already has a customer booked, the system refuses to delete it and tells you to reschedule or cancel that booking first. "Clear All Slots" removes only the open (unbooked) slots on that day.

Changes appear in Google Calendar shortly afterwards. It is not instant, so give it a minute or two.

---

## 7. Managing bookings (Scheduled Meetings)

Go to **Calendar & Bookings > Scheduled Meetings**.

![Scheduled Meetings list](screenshots/booking-08-scheduled-meetings.jpg)

*(Names and details in the screenshots are sample data.)*

The list shows each customer, their contact details, the date and time, and the status. Use **Search Customer** (name or email) and **Filter** to find someone, and **Clear** to reset.

### What the buttons do

| Button | Colour | What it does |
|---|---|---|
| **Eye** | Blue | Opens the full booking details. |
| **Calendar** | Orange | Moves the booking to a new date and time. |
| **Cross** | Red | Cancels the booking. |

### Viewing a booking

![Booking details](screenshots/booking-10-booking-details.jpg)

Shows the name, email, phone, date and time, and the **Google Meet link** for the call.

### Adding a meeting yourself

Click **Add Meeting** at the top right.

![Add Meeting form](screenshots/booking-09-add-meeting.jpg)

1. Enter the customer's **Name**, **Email** and **Phone**.
2. Pick the **Date**.
3. Choose one of the **Available Time Slots** shown for that date. Only open times are listed.
4. Click **Save Meeting**.

The meeting is added to your Google Calendar with a Meet link, and the customer is added as a guest.

### Rescheduling a booking

Click the orange calendar button on the booking.

![Reschedule dialog](screenshots/booking-11-reschedule.jpg)

1. Pick the **New Date**.
2. Choose a new time from **Available Time Slots**.
3. Click **Update Booking**.

The Google Calendar event moves to the new time, the customer's invitation is updated, and the old time becomes available again.

### Cancelling a booking

Click the red cross on the booking. Your browser asks **"Are you sure you want to cancel this booking?"**. Click **OK** to confirm.

- The booking is marked as cancelled (the record is kept).
- The event is removed from your Google Calendar, and **the customer receives Google's cancellation email**.
- The time becomes available again for other customers.

### What the status labels mean

| Status | Meaning |
|---|---|
| **Confirmed** | Booked and on your calendar. |
| **Rescheduled** | The booking was moved to a new time. |
| **Cancelled** | The booking was cancelled and the time is free again. |
| **Needs reschedule** | Needs your attention. Usually two customers tried to book the same time at once, or a booked slot was removed. Use the orange button to move the booking to a free time. |

---

## 8. Working from Google Calendar

Open Google Calendar on your phone or computer. Make sure **Stonebridge - Available Slots** is ticked in the left-hand list.

![Google Calendar showing the Available Slots calendar](screenshots/booking-12-google-calendar.jpg)

You will see green **Available (time - time)** entries for every open slot. When a slot is booked, its green entry disappears and a normal meeting appears on your main calendar.

### Booking someone yourself in Google Calendar

Either of these works:

- **Option A:** Open a green **Available** entry and add the person as a **Guest**.
- **Option B:** Create a normal event on your **main calendar** at the same time as an open slot.

Within a short time the website marks that slot as taken and removes the green entry.

**Tip:** To make sure the customer's name is recorded properly, do one of these:

1. In the event **description**, type `Name: Jane Smith` (and optionally `Phone: 07123 456789`). This is the most reliable way.
2. Add the customer as a **Guest** using their email address.
3. Put the name in the event **title**, e.g. `Meeting with Jane Smith`.

A longer meeting (for example one hour) automatically blocks the extra slots it covers, so customers cannot book into the middle of it.

### Moving a meeting in Google Calendar

Drag it to another **open** time and the website updates. The old time reopens and the new time is taken.

If you drag it onto a time that is **already booked**, the system protects the existing customer. It **puts your meeting back at its original time** and sends you an email titled *"Calendar Move Collision Prevented - Reverted"*. Choose a free time and try again.

### Deleting a meeting in Google Calendar

Delete it as normal. The website marks the booking cancelled, and the green Available entry comes back. For a longer meeting (more than one slot), every slot it covered turns green again.

### Deleting a green Available entry

If you delete an open green **Available** entry by mistake, the system puts it back within a short time, because the slot is still open on the website. To remove a slot properly, delete it in the **Availability Calendar** on the website. A green entry for a slot that is already booked is not restored.

The rest of this section walks through each option one step at a time, with screenshots and a short video for each.

> The screenshots and videos below were taken on a **test system with test customers** (Ajay Yadav and Chanchal Gupta), so nothing you see belongs to a real customer.

### Five rules that keep everything working

| # | Rule | Why it matters |
|---|---|---|
| 1 | **Use the exact start time of an open slot.** If a green entry says *Available (11:00 - 11:30)*, your meeting must start at 11:00. | The website only knows about your slot times. A meeting at 11:45 does not match any slot. |
| 2 | **Put the customer's name and phone in the event description** (`Name:` and `Phone:`), and add their email as a **Guest**. | This is how the website learns who the customer is. |
| 3 | **The website follows three things only:** a new booking, a **change of time**, and a **deletion**. | Changing the name, phone or guest on an existing meeting in Google does **not** update the website. If a name is wrong, delete the meeting and book it again. |
| 4 | **Give it a few seconds.** | Changes reach the website in the background, normally within seconds. Refresh the Scheduled Meetings page to see them. |
| 5 | **Google's "Send emails?" pop-up is your choice.** | **Send** emails the customer a Google invitation, update or cancellation. **Don't send** keeps it quiet. The website books, moves or cancels either way. When you book from a green slot, the customer first gets Google's own invitation (still showing the green ball); the website then sends the red booked invitation with the Meet link and withdraws the green one. |

---

### Option A: Use a green "Available" slot

Best when you can see the open time you want to fill. This is the most reliable method because the slot already has the right time.

#### A1. Create the booking (add a guest to a green slot)

1. Open Google Calendar and go to the week you want. Find the green **Available** entry for the time you want.
2. Open the entry (double-click it on a computer).
3. In **Add guests**, type the customer's email and press **Enter**.
4. In the description box you will see two ready-made lines, **Name:** and **Phone:**. Click at the end of each line and type the customer's details.
5. Click **Save**.

![Open slot with the guest added](screenshots/booking-13-optA-slot-open-guest-added.jpg)

*The green slot opened for editing, with the customer added as a guest. The slot's own details (Slot ID, Date ID) are for the system. Leave them alone.*

![Name and phone filled in](screenshots/booking-14-optA-name-phone-filled.jpg)

*The customer's name and phone typed after "Name:" and "Phone:". The title and times stay as they are.*

6. Google asks **"Would you like to send invitation emails to Google Calendar guests?"** Choose **Send** (the customer gets a Google invitation with the Meet link) or **Don't send**.

![Google's invitation prompt](screenshots/booking-15-optA-invite-prompt.jpg)

**What happens next (within a few seconds):**

- The green **Available** entry disappears.
- A red **Meeting with (customer name)** entry appears on your main calendar, with a Google Meet link and the customer as guest.
- The website lists the booking under **Scheduled Meetings** as **Confirmed**, with the name, email and phone.

![Google Calendar after booking](screenshots/booking-16-optA-google-result.jpg)

*On Thursday, the 11:00 green slot has turned into a red meeting. The 10:30 entry beside it is another earlier test booking.*

![Scheduled Meetings after booking](screenshots/booking-17-optA-website-result.jpg)

*The website shows the new booking at the top: Ajay Yadav, Confirmed, 26 Nov 11:00 AM.*

> **If you forget the Name line:** the booking is still saved, but it is called **"Customer Appointment"** because the website has no name to use. You can see this below. To fix it, delete the meeting and book it again with the name filled in.

![A booking saved without a name](screenshots/booking-27-name-missing-fallback.jpg)

#### A2. See the details (read)

- **In Google Calendar:** open the red meeting to see the guest, the Meet link and the notes.
- **On the website:** open **Calendar & Bookings > Scheduled Meetings** and click the blue eye button.

#### A3. Move the booking to another time (update)

1. In the week view, **drag** the red meeting onto another open time. The new time must be the **start** of a green slot (for example drag from 11:00 to 12:00).
2. Choose **Send** or **Don't send** on Google's update pop-up.

![Google's update prompt after dragging](screenshots/booking-18-optA-move-prompt.jpg)

![Meeting moved to 12:00](screenshots/booking-19-optA-moved-google.jpg)

*Google confirms "Event rescheduled to Nov 26, 12:00pm".*

**What happens next:** the website changes the booking to the new time, the old 11:00 slot becomes green again, and the 12:00 slot is taken.

![Scheduled Meetings after the move](screenshots/booking-20-optA-moved-website.jpg)

> **Note:** the meeting's *title* may still show the old time, such as "(11:00 - 11:30)". This is only text. The date and time fields, and the website, show the correct new time.

**If you drop it on the wrong time**, the system protects your customers and puts the meeting back (see *"Dropped it on the wrong time?"* below).

#### A4. Delete the booking (cancel)

1. Open the red meeting.
2. Click **More actions**, then **Delete**.
3. Choose **Send** or **Don't send** on Google's cancellation pop-up.

![More actions menu](screenshots/booking-21-optA-delete-menu.jpg)

![Cancellation prompt](screenshots/booking-22-optA-delete-prompt.jpg)

**What happens next:** the website marks the booking **Cancelled**, and the green **Available** entry returns so the time can be booked again.

![Google Calendar after deleting](screenshots/booking-23-optA-deleted-google.jpg)

![Scheduled Meetings after deleting](screenshots/booking-24-optA-deleted-website.png)

#### Watch it: Option A from start to finish

This short recording shows creating a booking from a green slot, moving it, and deleting it. The sequence is: add the guest and details, save, move to 12:00, then delete.

![Video: Option A, booking from a green slot](videos/booking-option-a-green-slot.gif)

*(If the animation does not play in your viewer, open the file `docs/videos/booking-option-a-green-slot.gif` directly.)*

---

### Option B: Create a normal event on your main calendar

Best when you are already creating an appointment in Google Calendar in the usual way and just want the website to notice it. It works as long as the start time matches an open slot.

#### B1. Create the booking

1. In Google Calendar, click **Create** and make an event on your **main calendar** (the one with your name, not the Available Slots calendar).
2. Set the **start time** to the start of an open green slot, for example **2:00pm** for *Available (14:00 - 14:30)*. A 30-minute event fills one slot.
3. Give it any **title**.
4. Add the customer's email under **Add guests**.
5. In the description box type:
   ```
   Name: Chanchal Gupta
   Phone: 07700 900222
   ```
6. Click **Save** and choose **Send** or **Don't send**.

![New event on the main calendar](screenshots/booking-28-optB-new-event.jpg)

*A new event at 2:00pm with the guest added and the Name and Phone lines in the description. Make sure the calendar shown under the Meet link is your main calendar.*

![Invitation prompt](screenshots/booking-29-optB-invite-prompt.jpg)

**What happens next:**

- The green **Available (14:00 - 14:30)** entry disappears.
- Your event turns red to show it is a confirmed booking.
- The website lists it as **Confirmed**.

![Google Calendar after the event is saved](screenshots/booking-30-optB-google-result.jpg)

*The 14:00 green slot has been replaced by the red "Consultation with Chanchal" event.*

![Scheduled Meetings after the event](screenshots/booking-31-optB-website-result.jpg)

**Things to know for Option B:**

| Situation | What happens |
|---|---|
| **The start time does not match an open slot** (for example 2:15pm, or a day with no slots) | The website **ignores** the event. It stays in your Google Calendar as a normal appointment, but **customers can still book that time on the website**. To stop that, remove the slot in the **Availability Calendar**. |
| **The time is already booked** | The website ignores the new event and the existing customer keeps the slot. |
| **The event is longer than 30 minutes** | It also takes the next slots it covers. A 1-hour event takes two slots. Customers cannot book inside it. |
| **No name in the description** | The booking is saved as **"Scott Direct Booking"**. |
| **No guest added** | The booking is saved, but it uses your own admin email instead of the customer's, so the customer is not listed on the booking. Always add the guest. |
| **Title** | If your title already contains the customer's name (like "Consultation with Chanchal Gupta"), it is kept and a red dot is added. Otherwise it is renamed to "Meeting with (name) (time)". |

#### B2. See the details (read)

Open the event in Google Calendar, or open the booking from **Scheduled Meetings** on the website.

#### B3. Move the booking (update)

Drag the event to the start of another **open** green slot (for example from 2:00pm to 2:30pm) and choose Send or Don't send.

![Event moved to 2:30pm](screenshots/booking-32-optB-moved-google.jpg)

The website changes the booking to the new time, the 2:00pm slot turns green again, and the 2:30pm slot is taken.

![Scheduled Meetings after the move](screenshots/booking-33-optB-moved-website.png)

#### B4. Delete the booking (cancel)

Open the event, click **More actions**, then **Delete**, and choose Send or Don't send. The website marks the booking **Cancelled** and the green slot comes back.

#### Watch it: Option B from start to finish

This recording shows creating the event, moving it from 2:00pm to 2:30pm, and deleting it.

![Video: Option B, booking from your main calendar](videos/booking-option-b-main-calendar.gif)

*(If the animation does not play in your viewer, open the file `docs/videos/booking-option-b-main-calendar.gif` directly.)*

---

### Which option should I use?

| | Option A: green slot | Option B: main calendar event |
|---|---|---|
| **How** | Add a guest to an existing green entry | Create a new event at a slot's start time |
| **Time can be wrong?** | No. The slot already has the right time. | Yes. If the time does not match a slot, nothing is booked. |
| **Name and phone** | Lines already waiting in the description | You type the lines yourself |
| **Title** | Renamed to "Meeting with (name)" for you | Kept if it already contains the customer's name, otherwise renamed for you |
| **Best for** | Filling a time you can see is open | Appointments you are already creating in Google Calendar |

If you are unsure, use **Option A**.

---

### Dropped it on the wrong time? (the "snap-back" safety)

If you move a meeting to a time that is **not** an open slot start (for example 11:45) or that is **already booked**, the website refuses the move and **puts the meeting back at its original time**. You also get an email titled *"Calendar Move Collision Prevented - Reverted"*. Nothing is lost.

![Dragged to 11:45, which is not a slot start](screenshots/booking-25-snapback-bad-time.jpg)

*Google shows "Event rescheduled to Nov 26, 11:45am". There is no slot at 11:45.*

![Meeting back at its original time](screenshots/booking-26-snapback-reverted.jpg)

*A few seconds later the meeting is back at 11:00 (Thursday).*

Tip: when dragging, line the meeting up with the top of a green slot, or open the meeting and type the new start time in the time box instead of dragging.

---

### Troubleshooting for calendar-side booking

| Problem | What to do |
|---|---|
| **The green slot did not disappear** | Wait a minute and refresh Google Calendar. Check the event starts at exactly the slot's start time and that it is on your **main** calendar, not the Available Slots calendar. |
| **The booking is not on the website** | Refresh **Scheduled Meetings**. If it is still missing, check the start time matches a slot, then tell your developer, who can check that the background jobs are running. |
| **The booking is called "Customer Appointment" or "Scott Direct Booking"** | No name was found. Delete the meeting and book it again with `Name:` filled in. |
| **I changed the name or phone and the website did not change** | This is expected. Only time changes and deletions are copied. Delete and re-book to correct the details. |
| **My meeting jumped back to its old time** | You dropped it on a time that is not a free slot start. Pick a green slot and try again. |
| **Customers can still book a time I blocked in Google Calendar** | A plain event that does not match a slot does not block the website. Remove the slot in **Availability Calendar** instead. |
| **I do not want the customer to get Google emails** | Choose **Don't send** on Google's pop-up. The booking still works. |

---

## 9. When customers book on the website

Customers choose a date and one of your open slots when they buy the booking product. After payment:

1. The booking appears under **Scheduled Meetings**.
2. It appears on your main Google Calendar with a Google Meet link and the customer as a guest.
3. The green Available entry for that time disappears.

If two customers somehow pick the same time at the same instant, the first one wins. The second booking is marked **Needs reschedule** and you receive an alert email so you can move them to another time.

---

## 10. Quick reference

| I want to... | Go to... |
|---|---|
| Change my usual weekly hours | Availability Templates > Edit Templates |
| Open up more dates for booking | Availability Templates > Generate Slots |
| Add or remove a time on one date | Availability Calendar > click the date |
| See who has booked | Scheduled Meetings |
| Add a booking for a customer | Scheduled Meetings > Add Meeting |
| Move a booking | Scheduled Meetings > orange calendar button |
| Cancel a booking | Scheduled Meetings > red cross button |
| Block time for myself | Remove the slots on that date in the Availability Calendar, or add your own event in Google Calendar |

---

## 11. Troubleshooting

| Problem | What to do |
|---|---|
| **No slots on the website or in Google Calendar** | You have not generated slots for those dates. Use **Generate Slots**. |
| **Green Available entries are missing in Google Calendar** | Make sure **Stonebridge - Available Slots** is ticked in Google Calendar. On a phone: Settings, then tap that calendar and turn **Sync** on. |
| **A change I made is not showing in Google Calendar yet** | Wait a minute or two and refresh. Changes are applied in the background. |
| **"Cannot remove slots because they have booked meetings"** | Reschedule or cancel that booking first, then remove the slot. |
| **The calendar page says "Google Sub-Calendar: Not Setup"** | Click **Sync / Setup Sub-Calendar** at the top right of the Availability Calendar page. If it says your Google sign-in has expired, ask your developer to reconnect your Google account. |
| **I got an alert about an expired Google connection** | Bookings are safely held and will be processed automatically once the connection is restored. Ask your developer to reconnect Google. |
| **I received "Calendar Move Collision Prevented - Reverted"** | You dragged a meeting onto a time that is already booked. Nothing is lost. Pick a free time. |
| **A booking says "Needs reschedule"** | Open **Scheduled Meetings** and use the orange button to move it to a free time. |

---

### Good habits

- Generate slots **monthly** so customers always have dates to choose from.
- Check **Scheduled Meetings** for any **Needs reschedule** items.
- Use the **Available Slots** calendar in Google Calendar as your quick view of what is still open.
