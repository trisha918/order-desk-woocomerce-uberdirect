=== Order Desk ===
Contributors: Mohammad Mohseni
Requires PHP: 8.0
Requires Plugins: woocommerce
Stable tag: 1.1.0

Order management for WooCommerce with branch permissions, Uber Direct tracking and kitchen printing.

== Development ==
Unlimited Exposure
https://unlimitedexposure.com/
Developer: Mohammad Mohseni
Email: 3sha.org@gmail.com

== Installation ==
1. Install and activate WooCommerce, then install Order Desk from the ZIP file.
2. Open Order Desk in WordPress admin. Configure the name, logo, refresh interval, preparation time and print sizes under General.
3. Under Branches and printers, select a branch. Uber Direct stores are imported from Uber Direct Integration. For pickup, register a separate WooCommerce shipping instance per branch. Orders without a branch use Main branch / Unassigned.
4. Under User access, choose a WordPress user and assign one role per branch. Save changes. Administrators can see every branch.
5. Open the dashboard from the admin menu or visit /order-desk/ on the site. Log in with the WordPress account. My settings controls the default view and branch, print preferences, sound, dark mode and compact layout.

== Order management ==
The dashboard, date filters, manual printing and preparation editor use the browser's local time zone. Automatic kitchen tickets use the WordPress time zone. The default board shows orders placed today. Open orders includes unfinished orders from earlier dates and any active Uber deliveries, even when the WooCommerce order is complete. Order history, search and date filters provide access to older records. Checkout drafts are available through the Checkout draft status filter.

Select an order to review its preparation stage, WooCommerce status and Uber delivery. Mark ready updates the preparation stage. Cancel order changes WooCommerce status only. Cancel delivery requests cancellation from Uber for an eligible delivery before pickup. It leaves the WooCommerce order open. Uber may charge a cancellation fee. Updating a WooCommerce status can trigger emails, payment-related actions or dispatch through other plugins.

Viewer: read-only order access.
Kitchen: preparation details and kitchen tickets, without customer contact fields or prices.
Operator: order updates, tracking and printing.
Branch manager: operator access plus branch reports.
Administrator: all branches, transfers and configuration. A transfer assigns the order to another branch in Order Desk. It does not reroute a previously dispatched Uber delivery.

== Uber Direct ==
Activate Uber Direct Integration and configure its credentials, stores and signed webhook. Order Desk uses the integration's delivery ID, organization ID and access token. While the dashboard is open, WooCommerce Action Scheduler requests updates for active deliveries. Keep WordPress scheduled jobs running. Refresh driver status requests the latest delivery directly. Driver information, ETA and proof links depend on the data returned by Uber.

Reports use recorded preparation start and ready times, driver arrival and pickup times, and scheduled delivery deadlines. A dash indicates that the required timestamps are unavailable. Driver arrival is estimated from the first imminent pickup event. Reports are grouped by the assigned branch.

== Printing ==
Open Order Desk > Print templates to edit the customer receipt, kitchen ticket or driver label. Customize the title, header, footer, font size, margins, spacing, default paper and visible sections. The sample preview updates immediately. Print sample uses fictional data and does not create an order or increment the print count.

The driver label includes a Code 128 barcode for printable ASCII order numbers up to 24 characters. For a 100 mm label, select 100 x 150 mm stock. For thermal receipts, select the matching roll width in the printer dialog. Download the updated Windows print agent to apply kitchen typography and spacing to automatic tickets.

Manual printing opens the browser print dialog. Select the matching paper size on the printer. Kitchen tickets, customer receipts and driver labels have separate layouts. A repeat print request is marked Reprint. The driver label contains the order reference, recipient, destination and delivery ID when available.

Automatic printing is off by default. To enable it:
1. Enable automatic kitchen printing in General and for the individual branch.
2. Generate a print key in Branches and printers. Copy it immediately. Generating a new key revokes the old one.
3. On a Windows computer with the printer installed, download printer.ps1. Start Windows PowerShell in the download folder and run the following command with your actual endpoint, branch ID and printer name.

.\printer.ps1 -Endpoint "https://example.com/wp-json/order-desk/v1/print" -Branch "main" -Printer "Kitchen"

4. Enter the print key when prompted. Keep the agent running. The dashboard can be closed. The agent requires HTTPS except on loopback addresses.
5. A new order entering Processing or On hold is queued once. The agent claims the job and sends it to the Windows print spooler. Check the order history for the result. If the connection fails after a job is claimed, verify the physical ticket before using manual reprint. Claimed jobs are not automatically sent a second time.
