# Scott Stonebridge Admin User Guide
## Managing Normal Email Readings & VIP Campaign Readings

---

> ### ⚠️ Important Note on Current Production Status
> **Please Note:** The **Automatic Background Sending** feature is currently **NOT enabled on production** because background automation services are pending final deployment.
>
> **What this means for you right now:**
> - When customers place orders on your website or through your campaigns, their orders and readings are **safely received and stored** in your admin dashboard.
> - The system will **never** process or send out emails automatically behind your back without your permission.
> - You have **100% full manual control**: you can review every reading, make edits or personal touches, and when you are ready, simply click the green **"Send Now"** button to deliver the email immediately (or click **"Mark as sent manually"** if you sent it from your own email account).

---

## Visual Roadmap: How the Entire Platform Works

```mermaid
flowchart TD
    classDef client fill:#e0e7ff,stroke:#6366f1,stroke-width:2px,color:#1e1b4b;
    classDef admin fill:#fef3c7,stroke:#f59e0b,stroke-width:2px,color:#78350f;
    classDef live fill:#ecfdf5,stroke:#10b981,stroke-width:2px,color:#064e3b;
    classDef hold fill:#fee2e2,stroke:#ef4444,stroke-width:2px,color:#7f1d1d;

    subgraph NormalFlow["🌟 1. NORMAL EMAIL READINGS"]
        A1["Client orders on Website / Shopify"] --> A2["Client answers questions at checkout"]
        A2 --> A3["Safety Check (Compliance Gate)"]
        A3 -->|Safe Inquiry| A4["AI generates personalized reading"]
        A3 -->|Medical / Legal / Crisis Flag| A5["Amber Alert: Compliance Hold"]
        A4 --> A6["Status: Generated (Ready for Scott)"]
        A5 --> A7["Scott reviews & decides"]
        A7 -->|Approved| A4
        A6 --> A8["Scott reviews, polishes & clicks 'Send Now'"]
    end

    subgraph VIPFlow["💎 2. VIP CAMPAIGN READINGS"]
        B1["Scott creates Campaign in Admin"] --> B2["Link Unlisted VIP Product & Craft Reading"]
        B2 --> B3["Test email sent to Scott's inbox"]
        B3 --> B4["Copy special Campaign Link"]
        B4 --> B5["Paste link into Klaviyo marketing email"]
        B5 --> B6["VIP subscriber clicks & purchases"]
        B6 --> B7["Order appears under Campaign Deliveries"]
        B7 --> B8["Scott reviews & clicks 'Send Now'"]
    end

    subgraph Delivery["📬 FINAL DELIVERY & PROOF"]
        A8 --> C1["Personalized Email Sent to Client"]
        B8 --> C1
        C1 --> C2["Shopify Order automatically marked Fulfilled"]
        C1 --> C3["Proof logged: Google SMTP 250 OK & Open Tracking"]
    end

    class A1,A2,B5,B6 client;
    class A6,A7,A8,B1,B2,B3,B4,B7,B8 admin;
    class C1,C2,C3 live;
    class A5 hold;
```

---

## Table of Contents
1. [Overview: The Two Reading Systems](#1-overview-the-two-reading-systems)
2. [Module 1: Normal Email Readings](#2-module-1-normal-email-readings)
   - [2.1 Syncing & Setting Up Reading Products](#21-syncing--setting-up-reading-products)
   - [2.2 Understanding the Reading Deliveries Screen](#22-understanding-the-reading-deliveries-screen)
   - [2.3 Reading Statuses & Visual Lifecycle](#23-reading-statuses--visual-lifecycle)
   - [2.4 Reviewing, Editing & Regenerating a Reading](#24-reviewing-editing--regenerating-a-reading)
   - [2.5 Dispatching & Managing Readings (Send, Resend, Cancel)](#25-dispatching--managing-readings-send-resend-cancel)
   - [2.6 Handling Compliance Holds (Visual Decision Tree)](#26-handling-compliance-holds-visual-decision-tree)
   - [2.7 Creating a Manual Reading (Offline / Custom Orders)](#27-creating-a-manual-reading-offline--custom-orders)
   - [2.8 Delivery Proof & Handling Customer Queries (Chargebacks)](#28-delivery-proof--handling-customer-queries-chargebacks)
   - [2.9 Customer History: How Repeat Customers Are Remembered](#29-customer-history-how-repeat-customers-are-remembered)
3. [Module 2: VIP & Campaign Readings (Unlisted Products)](#3-module-2-vip--campaign-readings-unlisted-products)
   - [3.1 How VIP Campaign Readings Work](#31-how-vip-campaign-readings-work)
   - [3.2 Managing Unlisted Products](#32-managing-unlisted-products)
   - [3.3 Creating a Marketing Campaign](#33-creating-a-marketing-campaign)
   - [3.4 Linking Products & Crafting the Campaign Reading](#34-linking-products--crafting-the-campaign-reading)
   - [3.5 Copying the Campaign Link for Klaviyo](#35-copying-the-campaign-link-for-klaviyo)
   - [3.6 Managing Campaign Deliveries](#36-managing-campaign-deliveries)
   - [3.7 Webhook Events (Shopify Connection Log)](#37-webhook-events-shopify-connection-log)
4. [Scott's Daily Routine (Visual Checklist & Flowchart)](#4-scotts-daily-routine-visual-checklist--flowchart)
5. [Quick Troubleshooting & FAQ](#5-quick-troubleshooting--faq)

---

## 1. Overview: The Two Reading Systems

Your admin portal gives you two distinct, powerful systems for delivering email readings:

```
┌────────────────────────────────────────────────────────────────────────┐
│                          YOUR ADMIN PORTAL                             │
├──────────────────────────────────┬─────────────────────────────────────┤
│   1. NORMAL EMAIL READINGS       │   2. VIP / CAMPAIGN READINGS        │
│   (Menu: "Email Readings")       │   (Menu: "Campaigns")               │
├──────────────────────────────────┼─────────────────────────────────────┤
│ • Bought on your main shop       │ • Linked exclusively to Klaviyo     │
│ • Customer answers custom        │   marketing campaigns               │
│   questions at checkout          │ • Products are unlisted & VIP-tagged│
│ • Unique AI reading generated    │ • Pre-crafted reading delivered to  │
│   live for each individual buyer │   all buyers of that special promo  │
│ • Custom prompt & format per     │ • Trackable campaign link pasted    │
│   reading product type           │   into your Klaviyo emails          │
└──────────────────────────────────┴─────────────────────────────────────┘
```

Both systems share the same high standards:
- Beautiful, personalized emails matching your brand styling.
- British spelling and natural, warm letter formatting.
- Live desktop and mobile preview so you see exactly what the client receives.
- Proof-of-delivery logging to protect you if a customer claims they didn't get their email.

### Your Admin Dashboard Overview
When you log in to your admin portal (`http://scott-stonebridge-mobile-api.test/admin/dashboard`), you will see the core control center:

![Admin Dashboard](screenshots/01-dashboard.png)
*Figure 1: Your Admin Dashboard. On the left sidebar, look for the dedicated **"Email Readings"** section (for regular store purchases) and the **"Campaigns"** section (for special VIP promotions).*

---

## 2. Module 1: Normal Email Readings

Normal readings are purchased by clients directly through your Shopify store (for example: *Tarot Future 2-Question Reading, Messages From Heaven, 12-Month Astrology, Love & Relationships*). During checkout, customers fill in answers to specific questions you've set up.

---

### 2.1 Syncing & Setting Up Reading Products

Where to find it: In the left sidebar, click **Email Readings → Reading Products**.

Here you manage the catalog of reading products, the questions customers answer, and the AI instructions that write the reading.

![Reading Products Catalog](screenshots/02-reading-products-list.png)
*Figure 2: Reading Products Catalog. You can see your 10 active reading products, how many question slots each has, and the green "Active" status.*

```
Sidebar Navigation:
  Core
  Availability & Calendar
  Audio Subscriptions
▼ Email Readings
    Readings              <-- Where daily customer orders appear
    Reading Products      <-- Where you configure products & questions
```

#### A. Syncing Products from Shopify (Visual Steps)

```mermaid
flowchart LR
    Step1["1. Click '↻ Sync from Shopify'"] --> Step2["2. Check Collections (e.g. Tarot Readings)"]
    Step2 --> Step3["3. Pick Specific Products"]
    Step3 --> Step4["4. Click 'Sync Selected'"]
    Step4 --> Result["✅ Products imported with zero manual typing!"]
```

![Sync Products from Shopify](screenshots/04-reading-sync-shopify.png)
*Figure 3: Sync Reading Products Screen. Simply check the collection in Step 1, select the products in Step 2, and click the green button to import them.*

1. Go to **Email Readings → Reading Products**.
2. Click the **"↻ Sync from Shopify"** button in the top right.
3. **Step 1 (Collections):** Check the box next to the Shopify collection(s) containing your reading products.
4. **Step 2 (Products):** A list of products from those collections will appear below. Check the products you want to offer as email readings.
5. Click **"Sync Selected Products"**. They will be imported into your admin portal automatically!

#### B. Structure of an Email Reading

Here is a visual mockup of how the reading email is assembled:

```
┌────────────────────────────────────────────────────────┐
│ [ Header Banner Image / Scott Stonebridge Logo ]       │
├────────────────────────────────────────────────────────┤
│ Dear Sarah,                                            │
│                                                        │
│ [ Email Content Intro Copy ]                           │
│ Thank you for connecting with me today. Here is your   │
│ personal reading for your questions...                 │
├────────────────────────────────────────────────────────┤
│ [ Personal Reading Body ]                              │
│                                                        │
│ ### Card 1: The Star                                   │
│ Warm, insightful guidance in natural flowing           │
│ paragraphs tailored to Sarah's situation...            │
│                                                        │
│ ### Looking Ahead                                      │
│ Further guidance and practical spiritual advice...     │
│                                                        │
│ ### From My Heart to Yours                             │
│ Uplifting British closing words with love & light.     │
├────────────────────────────────────────────────────────┤
│ [ Email Footer ]                                       │
│ Warm regards,                                          │
│ Scott Stonebridge                                      │
│ Support details & links                                │
└────────────────────────────────────────────────────────┘
```

#### C. Editing a Reading Product
Click **"Edit"** next to any reading product to customize its setup:

![Reading Product Setup & Question Slots](screenshots/03-reading-product-setup.png)
*Figure 4: Product Edit Screen. Notice the Question Slots section where you configure checkout questions, the Prompt Template, and the Live Test Prompt tool at the bottom.*

1. **Basic Details:**
   - **Name:** The title shown in your admin.
   - **Slug:** Web-friendly identifier (generated automatically).
   - **Email Subject:** The subject line your customer will see (e.g. *Your Personal Tarot Reading from Scott Stonebridge*).

2. **The Two Important Checkboxes:**
   - **Active:** Keep this checked! When active, customers can see and answer the questions at checkout.
   - **Automation Enabled:** Controls whether the system automatically generates and sends emails on purchase. *(Note: Leave this unchecked for now while production automation is being completed).*

3. **Email Template (Branding & Messages):**
   - **Header Banner Image:** Upload a decorative banner image for the top of the email. If left blank, it uses your main website logo.
   - **Email Content (Intro):** An opening greeting that appears right above the reading. You can use `@{{ $customerName }}` to automatically insert the customer's name!
   - **Email Footer:** Your personal sign-off, closing thoughts, or contact info that appears at the bottom.

4. **Question Slots (Customer Checkout Questions):**
   - This controls the exact questions your customer is asked at checkout.
   - Each row has a **Key** (e.g. `question_1`), a **Customer-Facing Label** (e.g. *What area of your life would you like guidance on?*), and whether it is **Required**.
   - Click **"+ Add Slot"** to add more questions, or the red **"×"** to remove one.

5. **Prompt Template (AI Instructions):**
   - This guides the AI on how to conduct that specific reading in your voice.
   - For example:
     - *Tarot readings* instruct the AI to draw and name real tarot cards (like *The Star* or *Three of Cups*).
     - *Messages from Heaven* instruct the AI to use gentle spiritual mediumship tone with no tarot cards.
     - *12-Month Astrology* breaks down guidance into four seasonal quarters.

6. **"Test Prompt" Tool (Try Before You Save):**
   - At the bottom of the page, you can type a test customer name and sample answers, then click **"▶ Run Test"**.
   - The system will immediately generate a sample reading so you can verify the tone and quality right there on your screen!

---

### 2.2 Understanding the Reading Deliveries Screen

Where to find it: In the left sidebar, click **Email Readings → Readings**.

This is your main daily workstation where every reading ordered by a customer arrives.

![Reading Deliveries List](screenshots/06-email-readings-list.png)
*Figure 5: The Readings Dashboard. You can search by customer email/name, filter by status or engagement, view order details, and click the blue "View" button to inspect any reading.*

#### Filter & Search Bar
At the top of the page, you can quickly find any reading:
- **Search Box:** Type a customer's name, their email address, or their Shopify Order number (e.g. `#1042`).
- **Status Filter:** Filter by *Pending, Generated, Sent, Compliance Hold, Failed, etc.*
- **Engagement Filter:** Filter by *Opened, Proxy Opened, or Unopened*.
- **From / To Dates:** View orders from a specific date range.
- **Export CSV Button:** Download a spreadsheet of your readings for your records or bookkeeping.

---

### 2.3 Reading Statuses & Visual Lifecycle

Every reading follows a clear, safe, and controlled path:

```mermaid
stateDiagram-v2
    [*] --> Pending: Customer places order
    Pending --> Generated: AI drafts reading text
    Pending --> ComplianceHold: Sensitive topic detected
    
    ComplianceHold --> Pending: Scott clicks "Approve & Generate"
    ComplianceHold --> Cancelled: Scott clicks "Cancel"
    ComplianceHold --> Sent: Scott clicks "Mark Sent Manually"
    
    Generated --> Sending: Scott clicks "Send Now"
    Generated --> Cancelled: Customer cancelled/refunded
    
    Sending --> Sent: Delivered to client inbox
    Sending --> Failed: Network/SMTP timeout
    
    Failed --> Pending: Scott clicks "Reactivate"
    Cancelled --> Pending: Scott clicks "Reactivate"
    
    Sent --> [*]: Shopify order fulfilled
```

#### Status Badges Reference Table

| Status Badge | Visual Badge | What It Means | What Scott Should Do |
|---|:---:|---|---|
| **Pending** | `🟡 PENDING` | Order received; waiting for reading text to be generated. | Give it a few moments, or open it and click **"Send Now"** to generate immediately. |
| **Generated** | `🔵 GENERATED` | Reading text is created and ready for review. | Open the reading to review the text. Click **"Send Now"** to deliver. |
| **Sending** | `🔷 SENDING` | Currently transmitting to customer's email (takes seconds). | Page is temporarily frozen while sending. Refresh in 30 seconds. |
| **Sent** | `🟢 SENT` | Successfully delivered to client's email inbox! | Done! You can view delivery proof or click **"Resend Email"** if needed. |
| **Compliance Hold** | `🟠 COMPLIANCE HOLD` | Sensitive question detected (medical, legal, or extreme crisis). | Review the hold reason. Click **"Approve & Generate"** if safe, or **"Cancel"**. |
| **Failed** | `🔴 FAILED` | Technical or formatting error occurred. | Open reading, review error message, adjust text, and click **"Reactivate"**. |
| **Cancelled** | `⚪ CANCELLED` | Order was refunded or cancelled. No email will send. | No action needed. Can be reactivated if cancelled by mistake. |
| **Unfulfilled** | `⚠️ UNFULFILLED` | Email was sent, but Shopify order status wasn't updated. | Click **"Retry Fulfilment"** on the reading page to update Shopify. |

---

### 2.4 Reviewing, Editing & Regenerating a Reading

When you click **"View"** or **"Edit"** on any customer reading:

![Reading Detail & Email Preview](screenshots/07-reading-detail-view.png)
*Figure 6: Reading Detail View. On the left: customer questions, reading response, legal audit trail, and live email preview (with Desktop and Mobile tabs). On the right: order details and action buttons ("Send Now", "Cancel", "Mark as sent manually").*

```
┌──────────────────────────────────────────┬───────────────────────────────┐
│ MAIN COLUMN                              │ SIDEBAR                       │
├──────────────────────────────────────────┼───────────────────────────────┤
│ 1. Customer Questions & Answers          │ Details:                      │
│    Shows exactly what the client asked   │ • Status badge                │
│    and typed at checkout                 │ • Customer Name & Email       │
│                                          │ • Shopify Order #             │
│ 2. Reading Text (Visual Editor)          │ • Tokens used & Date stamps   │
│    Review the reading paragraphs         │                               │
│                                          │ Action Buttons:               │
│ 3. Delivery & Legal Audit Trail          │ • [ Send Now ]                │
│    Shows SMTP proof & open tracking      │ • [ Approve & Generate ]      │
│                                          │ • [ Cancel ]                  │
│ 4. Live Email Preview                    │ • [ Mark as sent manually ]   │
│    Desktop & Mobile interactive preview  │ • [ Retry Fulfilment ]        │
└──────────────────────────────────────────┴───────────────────────────────┘
```

#### Visual Decision Tree for Reviewing a Reading

```mermaid
flowchart TD
    Start["Open Reading in Admin"] --> CheckText{"Inspect the Reading Text"}
    
    CheckText -->|It looks wonderful!| Send["Click Green 'Send Now' Button"]
    
    CheckText -->|Needs small edits| Edit["Edit directly in the text editor like Microsoft Word"]
    Edit --> Save["Click 'Save Changes'"]
    Save --> Send
    
    CheckText -->|Want AI to change direction| Instruction["Type instruction into 'Instruction to Scott-AI'"]
    Instruction --> Regen["Click '↻ Regenerate' button"]
    Regen --> CheckText
    
    CheckText -->|Already sent outside via Gmail| Manual["Click 'Mark as sent manually'"]
```

#### How to Polish or Change a Reading:
1. Click **"Edit Reading"**.
2. **Direct Editing:** You can click inside the response text box and type just like in Microsoft Word or Google Docs. Add a personal note, tweak a phrase, or rewrite any paragraph.
3. **"↻ Regenerate" with AI Guidance:**
   - Want the AI to adjust the reading for you?
   - In the **"Instruction to Scott-AI"** box, type a simple direction, such as:
     - *"Make the tone warmer and more encouraging"*
     - *"Focus more deeply on her new career path"*
     - *"Shorten the reading to 3 flowing paragraphs"*
   - Click the blue **"↻ Regenerate"** button.
   - The AI will draft an updated version. You can review it, tweak it further, and click **"Save Changes"**.
4. **Live Email Preview:**
   - Look at the **Live Email Preview** window.
   - Switch between **Desktop (640px)** and **Mobile (375px)** buttons to see exactly how your reading renders on a mobile phone vs desktop computer!

---

### 2.5 Dispatching & Managing Readings (Send, Resend, Cancel)

On the reading detail page, your action buttons are located in the right-hand box:

```
┌───────────────────────────────────────┐
│        READING ACTION BUTTONS         │
├───────────────────────────────────────┤
│ [  Send Now / Resend Email  ] (Green) │ <-- Dispatches email immediately
│ [    Approve & Generate     ] (Blue)  │ <-- Only for Compliance Holds
│ [        Reactivate         ] (Blue)  │ <-- If cancelled or failed
│ [          Cancel           ] (Grey)  │ <-- If customer refunded
│ [   Mark as sent manually   ] (Border)│ <-- If emailed from private Gmail
│ [     Retry Fulfilment      ] (Orange)│ <-- If Shopify didn't update
└───────────────────────────────────────┘
```

#### 1. "Send Now" (Green Button)
- Sends the finished email to the customer's email address immediately.
- If the reading text was not generated yet, it generates it first, then sends it.
- Updates the order in Shopify to "Fulfilled" automatically.

#### 2. "Resend Email" (Available once Sent)
- If a customer messages you saying: *"I accidentally deleted my reading email"* or *"It went to my spam folder, could you resend it?"*
- Simply open their reading and click **"Resend Email"**. A fresh copy will be delivered straight away.

#### 3. "Mark as sent manually" (Grey Outline Button)
- Use this if you emailed the customer directly from your personal Gmail or talked with them offline.
- The system will update the reading status to **Sent (Manually)** without sending an automated email.
- You can tick the **"Skip Shopify fulfilment"** checkbox if you don't want Shopify updated, or leave it unticked to fulfill the order in Shopify.

#### 4. "Cancel" (Grey Button)
- If the customer requested a refund or cancelled their purchase.
- Marks the reading as **Cancelled** so no email will ever be sent.

#### 5. "Reactivate" (Blue Button)
- If a reading was previously marked *Failed* or *Cancelled*, clicking **"Reactivate"** puts it back into your active list so you can work on it and send it.

---

### 2.6 Handling Compliance Holds (Visual Decision Tree)

Your system has an automated safety net called the **Compliance Gate**. It checks customer questions for sensitive topics to protect you legally and ethically.

```mermaid
flowchart TD
    Inbound["Customer submits questions at checkout"] --> Scan{"Compliance Gate scans text"}
    
    Scan -->|Standard spiritual questions| Pass["✅ Safe: AI generates reading text -> Status: Generated"]
    
    Scan -->|Critical boundary detected| Hold["⚠️ Status: Compliance Hold (Alerts Scott)"]
    
    subgraph Triggers["What causes a Hold?"]
        T1["Medical diagnoses, prescriptions, surgery outcomes"]
        T2["Pregnancy health outcomes"]
        T3["Extreme distress, self-harm, or suicide crisis"]
        T4["Court / criminal verdicts or gambling predictions"]
    end
    
    Hold -.-> Triggers
    
    Hold --> Review["Scott opens reading & inspects the question"]
    
    Review -->|Inquiry is harmless grief or bereavement| Opt1["Click 'Approve & Generate' -> Reading generated safely"]
    Review -->|Inquiry is unsafe or crisis-related| Opt2["Click 'Cancel' & issue refund in Shopify"]
    Review -->|Scott responded personally offline| Opt3["Click 'Mark as sent manually'"]
```

---

### 2.7 Creating a Manual Reading (Offline / Custom Orders)

Sometimes a client pays you directly, requests a reading by phone, or is a personal friend. You can create a reading for them without them going through Shopify:

![Manual Reading Creation Form](screenshots/05-new-reading-manual.png)
*Figure 7: New Reading (Manual) Form. Select any reading product, enter the customer's email and name, fill in their questions, and click "Create & Generate".*

```mermaid
flowchart LR
    M1["1. Click '+ New Reading'"] --> M2["2. Select Product (e.g. Tarot 2-Q)"]
    M2 --> M3["3. Enter Client Name & Email"]
    M3 --> M4["4. Type Client's Questions"]
    M4 --> M5["5. Click 'Create & Generate'"]
    M5 --> M6["6. Review reading & click 'Send Now'"]
```

---

### 2.8 Delivery Proof & Handling Customer Queries (Chargebacks)

If a customer contacts you or files a dispute claiming: *"I never received my reading!"*, you have rock-solid legal evidence right inside their reading record:

```
┌────────────────────────────────────────────────────────────────────────┐
│                   DELIVERY & LEGAL AUDIT TRAIL                         │
├──────────────────────────────────┬─────────────────────────────────────┤
│ 🛡️ SERVER DELIVERY PROOF         │ 👁️ CUSTOMER ENGAGEMENT               │
├──────────────────────────────────┼─────────────────────────────────────┤
│ Google SMTP Status:              │ Open Status:                        │
│ [ Delivered (250 OK) ] (Green)   │ [ Opened (Direct) ] or [ Proxy ]    │
│                                  │                                     │
│ Accepted by Mail Server at:      │ First Opened:                       │
│ 16 Nov 2026, 14:22:15 GMT        │ 16 Nov 2026, 14:35:10 GMT           │
│                                  │                                     │
│ RFC Message-ID:                  │ Total Opens:                        │
│ <a8f2...78@mail.scottstonebridge>│ 3 times                             │
│                                  │                                     │
│ SMTP Response:                   │ Client IP & Device:                 │
│ 250 2.0.0 OK gsmtp accepted      │ 82.132.x.x (Apple Mail / iPhone)    │
└──────────────────────────────────┴─────────────────────────────────────┘
```

#### How to Win a Chargeback Dispute in 3 Steps:
1. Open the customer's reading.
2. Take a screenshot of the **Delivery & Legal Audit Trail** card (shown in *Figure 6*).
3. Submit the screenshot to Shopify / Stripe / PayPal as fulfillment proof. The official `250 OK` server handshake and `RFC Message-ID` prove that the customer's mail provider officially accepted the email!

---

### 2.9 Customer History: How Repeat Customers Are Remembered

When someone who has ordered from you before places a new order (any reading product), the AI is shown what they asked before and a short summary of what you told them, so the new reading can pick up where you left off instead of starting from scratch.

**Who counts as the same customer?** The same email address (capital letters don't matter) or the same Shopify customer account. If someone uses two different emails as a guest, they are treated as two people.

**What the AI sees for each earlier order:**
| Earlier order | What is shared |
|---|---|
| Already **sent** | The customer's questions and answers, plus a short **History Digest** of what the reading told them |
| Ordered but **not sent yet** (Pending, Generated, Sending) | Only their questions and answers. The AI is told not to claim it has already told them anything about it |
| Failed, Cancelled or on Compliance Hold | Nothing. These are never shared |

Photos are never re-sent; they show to the AI only as "photo supplied".

**On a reading's detail page** you'll find a **Customer History** card:
1. **History digest of this reading** (sent readings only). A few sentences written automatically about a minute after the email goes out.
   - **Save digest** lets you correct it by typing. Clear the box and save to remove it.
   - **Regenerate digest** asks the AI to write it again. If you wrote it yourself, tick **Replace the hand-written digest** first.
   - Changing the digest never changes the email the customer received.
2. **History used for this reading.** Which earlier readings were shown to the AI when this one was written (click a number to open it). Empty means this customer had no earlier orders it could use.
3. **History this customer's next order would receive.** A preview of exactly what the AI would be shown if they ordered again, so you can check nothing is wrong or missing.

**Good to know**
- A wrong digest quietly affects that customer's later readings. If a reading mentions something you never said, check this card first.
- If a customer asks you to forget their details, delete their readings; their history goes with them.
- The AI is asked to refer back to the customer's history at least once, but it is an instruction, not a guarantee. Read repeat customers' readings before sending when you can.
- In **Reading Products → Test Prompt** you can type **Sample customer history** to see how a prompt behaves for a returning customer. Nothing is saved.

---

## 3. Module 2: VIP & Campaign Readings (Unlisted Products)

VIP Readings are special promotional readings you send to your subscriber list via **Klaviyo** (or other email marketing tools). 

Unlike normal readings where each customer gets a live AI-generated response based on checkout questions, **VIP Campaign Readings deliver a high-value, pre-crafted reading or guidance message** that you prepare in advance for that specific promotion.

---

### 3.1 How VIP Campaign Readings Work

```mermaid
sequenceDiagram
    autonumber
    actor Scott
    participant Admin as Admin Portal
    participant Shopify
    participant Klaviyo
    actor VIP as VIP Subscriber

    Scott->>Shopify: Tags unlisted product with "vip"
    Scott->>Admin: Creates Marketing Campaign & crafts Reading response
    Admin->>Scott: Generates unique Campaign Link
    Scott->>Klaviyo: Pastes Campaign Link into Email Newsletter
    Klaviyo->>VIP: Delivers promotional newsletter
    VIP->>Shopify: Clicks link & purchases reading
    Shopify->>Admin: Notifies Admin with campaign attribution
    Admin->>Admin: Pairs pre-crafted reading with order
    Scott->>Admin: Reviews order & clicks "Send Now"
    Admin->>VIP: Delivers beautiful VIP Reading email!
```

---

### 3.2 Managing Unlisted Products

Where to find it: In the left sidebar, click **Campaigns → Unlisted Products**.

```
Sidebar Navigation:
▼ Campaigns
    Marketing Campaigns   <-- Where you create & manage campaigns
    Unlisted Products     <-- Catalog of unlisted products from Shopify
    Deliveries            <-- Where customer campaign orders arrive
    Webhook Events        <-- Technical connection log from Shopify
```

![Unlisted Products with VIP Badges](screenshots/10-unlisted-products-vip.png)
*Figure 8: Unlisted Products Screen. The yellow "VIP" badge confirms that the product carries the VIP tag in Shopify and is eligible for marketing campaigns.*

1. **Syncing from Shopify:**
   - Click the blue **"↻ Sync Now"** button in the top right.
   - The system scans Shopify and updates all unlisted products.
   - Products tagged with `vip` in Shopify will proudly display a yellow **"VIP"** badge.
2. **Setting Product Defaults:**
   - Click **"Edit"** next to any unlisted product.
   - Here you can set default header banners, intro copy, and footer copy for that product so you don't have to re-upload them every time you use it in a campaign.

---

### 3.3 Creating a Marketing Campaign

Where to find it: In the left sidebar, click **Campaigns → Marketing Campaigns**.

![Marketing Campaigns List](screenshots/08-marketing-campaigns-list.png)
*Figure 9: Marketing Campaigns Registry. View active campaigns, their unique campaign keys, and linked product counts.*

1. Click the blue **"+ New Campaign"** button in the top right.
2. Fill in the simple form:
   - **Name:** A friendly name for your promotion (e.g. *New Year VIP Forecast 2027*).
   - **Campaign Key:** A short code with dashes (e.g. `new-year-vip-2027`). If you leave it blank, the system creates it from your name.
   - **Klaviyo Campaign ID:** (Optional) If you want to jot down your Klaviyo campaign reference for your own notes.
   - **Status:** Choose **Active** (so purchases can be linked).
3. Click **"Create Campaign"**.

---

### 3.4 Linking Products & Crafting the Campaign Reading

On the campaign detail page, you will see the **"Link a product"** card and the linked products list:

![Campaign Product Linking & Response Editor](screenshots/09-campaign-manage-product.png)
*Figure 10: Campaign Management Screen. Notice the "Link a product" picker at the top, and under "Linked products", the Campaign Link with the "Copy" button, and actions to "Preview Email" or "Edit Response".*

```mermaid
flowchart TD
    Pick["1. Pick Unlisted VIP Product & Variant"] --> Choice{"2. How would you like to prepare the reading?"}
    
    Choice -->|Option A: Generate with AI| AI["Scott-AI drafts reading"]
    AI --> Val{"Automated Quality & Letter Check"}
    Val -->|Passes formatting| Accept["Click 'Accept & Save Response'"]
    Val -->|Formatting notice| Tweak["Tweak in editor & click 'Re-check Formatting'"]
    Tweak --> Accept
    
    Choice -->|Option B: Manual Writing| Manual["Type or paste bespoke message in editor"]
    Manual --> SaveMan["Click 'Save Manual Response'"]
    
    Accept --> Test["3. Click 'Send Test to Me' to preview in your own email"]
    SaveMan --> Test
    Test --> Link["4. Copy unique Campaign Link for Klaviyo!"]
```

#### Step 1: Select Your Product
- In the **Unlisted Shopify Product** box, start typing the name of your VIP product.
- Click on the product from the dropdown list.
- If it has multiple variants (e.g. Single Question vs 3 Questions), pick the variant.

#### Step 2: Choose How to Prepare the Reading Text
You have two great options:

- **Option A: "Generate with AI"**
  - Choose this if you want Scott-AI to write the reading for you.
  - Type your prompt instructions (e.g. *A powerful psychic forecast for the upcoming season, sharing messages of hope and spiritual alignment*).
  - Click **"Generate with AI"**.
  - The system will draft the reading and automatically run a **Quality & Formatting Check** to make sure it reads like a personal letter from you (natural paragraphs, British spelling, no robotic bullet points, and ends with your signature "From My Heart to Yours").
  - If any small formatting recommendations appear, adjust the text in the editor and click **"Re-check Formatting"**.
  - When you love it, click **"Accept & Save Response"**.

- **Option B: "Paste manual response"**
  - Choose this if you want to write the reading entirely yourself or paste text you previously wrote.
  - Simply type or paste your message into the rich-text box and click **"Save Manual Response"**.

#### Step 3: Check Live Preview & "Send Test to Me"
- Under the linked product, click **"Preview Email"**.
- You can inspect the email in both Desktop and Mobile views.
- **Send Test to Me:** Click this button to immediately send a real sample email directly to your personal admin inbox! You can open it on your phone or laptop to verify that it looks 100% perfect before sending your campaign out to thousands of subscribers.

---

### 3.5 Copying the Campaign Link for Klaviyo

Once your product is linked and the response is saved:
1. Look at the **"Campaign Link"** column next to your product (seen in *Figure 10*).
2. You will see a link and a **"Copy"** button.
3. Click **"Copy"**.
4. In your Klaviyo email template, paste this link onto your call-to-action button (e.g. *"Claim Your VIP Reading Now"*).

> **Why this link is special:**
> It securely carries your campaign code into Shopify's checkout. When the customer buys, the system immediately recognizes which VIP promotion they bought and pairs it with the exact reading you prepared!

---

### 3.6 Managing Campaign Deliveries

Where to find it: In the left sidebar, click **Campaigns → Deliveries**.

Whenever a subscriber buys through your campaign link, their order appears here:

![Campaign Deliveries List](screenshots/11-campaign-deliveries-list.png)
*Figure 11: Campaign Deliveries Screen. Shows each customer order, which campaign and product they purchased, scheduled and sent timestamps, and quick action buttons.*

1. **Viewing Orders:**
   - See the customer's name, email, order number, campaign name, product, and status.
   - Use the search bar or filters (by Campaign, Status, or Date) to find specific orders.
2. **Reviewing and Sending:**
   - Click **"View"** to open any delivery.
   - You can see the customer details, the pre-crafted reading, and the live email preview.
   - Click the green **"Send Now"** button to deliver the reading email to the customer.

![Campaign Delivery Detail Screen](screenshots/12-campaign-delivery-detail.png)
*Figure 12: Campaign Delivery Detail View. Displays campaign pairing, pre-crafted reading response, delivery audit trail, live preview, and action buttons.*

3. **What if a customer bought without the campaign link? ("Attribution Failure")**
   - If a customer bought a VIP product directly without using your special Klaviyo link, the system won't know which campaign reading they should get.
   - The order will appear with an alert note: *"No Campaign Product resolved"*.
   - Don't worry! Simply click **"Edit"**, choose the correct campaign from the dropdown, and click **"Save Changes"**. The reading is immediately paired and ready to send!

---

### 3.7 Webhook Events (Shopify Connection Log)

Where to find it: In the left sidebar, click **Campaigns → Webhook Events**.

This is a transparent activity feed showing every order notification received from Shopify:
- Shows the Order ID, whether it was processed, and the exact timestamp.
- If Shopify ever sent an order but your internet or server had a momentary hiccup, the event will have a yellow **"Replay"** button. Clicking "Replay" will reprocess the order smoothly.
- Normally, you won't need to touch this screen unless you want to confirm that Shopify successfully notified the system about an order.

---

## 4. Scott's Daily Routine (Visual Checklist & Flowchart)

Here is a visual roadmap of your morning routine:

```mermaid
flowchart TD
    Start(["☀️ Start Morning Admin Check"]) --> Step1["1. Open 'Email Readings → Readings'"]
    Step1 --> FilterGen["Filter by Status: 'Generated'"]
    FilterGen --> ReviewReadings["Review readings & click green 'Send Now'"]
    
    ReviewReadings --> Step2["2. Check for Amber 'Compliance Hold' Badges"]
    Step2 --> CheckHold{"Any Held Readings?"}
    CheckHold -->|Yes| InspectHold["Inspect customer question -> Click 'Approve' or 'Cancel'"]
    CheckHold -->|No| Step3["3. Open 'Campaigns → Deliveries'"]
    InspectHold --> Step3
    
    Step3 --> SendVIP["Check new VIP Campaign orders -> Click 'Send Now'"]
    
    SendVIP --> Step4["4. Check for Orange 'Unfulfilled' Badges"]
    Step4 --> CheckUnfulfilled{"Any Unfulfilled?"}
    CheckUnfulfilled -->|Yes| Retry["Click 'Retry Fulfilment' to sync Shopify"]
    CheckUnfulfilled -->|No| Done(["🎉 All readings delivered & orders fulfilled!"])
    Retry --> Done
```

---

## 5. Quick Troubleshooting & FAQ

#### Q1: Why haven't readings been sent automatically?
**Answer:** As noted at the top of this guide, automatic background sending is currently turned off on production while final background server services are deployed. All orders wait safely for you in the dashboard so you can review them and click **"Send Now"**.

#### Q2: A customer says they didn't receive their reading email. What should I do?
1. Go to **Email Readings → Readings** and search for their email address or order number.
2. Check the Status:
   - If it says **Generated**: Click **"Send Now"** to deliver it.
   - If it says **Sent**: Open the reading and check the **Delivery & Legal Audit Trail** card. If it says `Delivered (250 OK)`, the email arrived at their mail provider.
   - Advise them to check their Spam or Junk folder, or simply click the green **"Resend Email"** button to send them a fresh copy right away!

#### Q3: Can I change an email reading after the AI generates it?
**Yes, absolutely!** You can click **"Edit Reading"** at any time. You can edit the text directly in the visual editor, or use the **"Instruction to Scott-AI"** box and click **"↻ Regenerate"** to have the AI rewrite it to your liking before you click Save.

#### Q4: What does "Proxy Opened" mean under Engagement?
Many email providers (especially Apple Mail and Gmail) protect user privacy by pre-loading email images through privacy proxy servers. "Proxy Opened" means the email arrived and the email service loaded the image assets. "Direct Opened" means the customer personally opened the email in their client. Both prove successful delivery!

#### Q5: What if I already emailed the client personally from my own email address?
Simply open their reading in the admin portal and click **"Mark as sent manually"**. This updates your dashboard to *Sent* and marks the order fulfilled in Shopify without sending a duplicate automated email.

#### Q6: How do I test a new campaign before sending it to my Klaviyo list?
On your Marketing Campaign page, click **"Preview Email"** under the linked product, and click **"Send Test to Me"**. The system will send a live preview directly to your inbox so you can review it on your phone and computer with zero impact on customer data.

---

*Need technical assistance? Your development team is available to assist with any questions or settings.*
