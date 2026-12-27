# Order Desk for WooCommerce and Uber Direct

Order Desk gives store staff a front-end dashboard for managing orders across branches. It runs alongside WooCommerce and can connect to [Uber Direct Integration](https://github.com/trisha918/Uber-Direct) for courier tracking.

[Download the latest installable ZIP](https://github.com/trisha918/order-desk-woocomerce-uberdirect/releases/latest) · [Version history](CHANGELOG.md) · [WordPress setup guide](order-desk/readme.txt)

## Install

1. Activate WooCommerce on a WordPress site running PHP 8.0 or later. Order Desk supports WooCommerce High-Performance Order Storage (HPOS) and legacy order storage.
2. Download `order-desk-1.1.0.zip` from the release assets. In WordPress, choose **Plugins → Add New Plugin → Upload Plugin**, upload the ZIP and activate **Order Desk**.
3. In **Order Desk → General**, set the dashboard name, logo, refresh interval and preparation time. Set the paper sizes under **Print templates**.
4. In **Branches and printers**, select an imported Uber store, assign a WooCommerce shipping instance to a pickup branch, or create a standalone branch. Orders without a mapping use **Main branch / Unassigned**.
5. In **User access**, select a WordPress user and assign a role for each branch. Administrators can access all branches.
6. Choose **Open dashboard** or sign in at `/order-desk/` relative to the site's home URL. For a site installed at `/shop/`, the dashboard is at `/shop/order-desk/`.

## Daily operations

| View | What it shows |
| --- | --- |
| Today’s board | Orders placed today in the viewer’s device time zone, grouped by preparation stage. |
| Open orders | Unfinished orders across dates and active Uber deliveries, including deliveries for completed WooCommerce orders. |
| Order history | Earlier orders. Use the **Checkout draft** status filter to find drafts. |
| Needs attention | Orders with preparation delays, stale tracking, delivery issues or printing errors. |
| Reports | Branch averages for preparation, driver waiting and scheduled delivery delays when timestamps are available. |

Search by order number, customer, email, phone or delivery ID. Select a card or order number to open the detail panel. Access a specific order with `/order-desk/?order=123` using its WooCommerce ID. **My settings** controls the default view, branch, manual paper size, sound, density and dark mode. **Save view** stores a filter combination for the signed-in user.

### Order and delivery actions

- **Start preparing**, **Mark ready** and **Mark handed off** update the preparation stage. **Ready by** uses the viewer’s local date and time.
- **Order settings → WooCommerce status → Apply** updates the store order. WooCommerce and other plugins may send emails or trigger dispatch on status changes.
- **Cancel order** changes the WooCommerce status only. Check the Uber section separately if a courier is assigned.
- **Cancel delivery** requests cancellation from Uber for an eligible delivery before pickup. The WooCommerce status stays unchanged. Uber may charge a cancellation fee. Refresh the delivery if the result is uncertain.

## Branch permissions

| Role | Access |
| --- | --- |
| Viewer | Read order and delivery information. |
| Kitchen | Review items and notes, update preparation and print kitchen tickets. Customer contact fields and prices are hidden. |
| Operator | Manage orders, refresh tracking, request eligible cancellations and print. |
| Branch manager | Operator permissions plus reports for assigned branches. |
| Administrator | All branches, configuration and transfers with a recorded reason. A branch transfer changes the dashboard assignment only. |

## Uber Direct

Activate Uber Direct Integration and configure credentials, stores and signed webhooks. Order Desk reads the existing delivery and organization IDs. Keep WooCommerce Action Scheduler running for background refreshes. An open order panel also checks active deliveries periodically. Choose **Refresh driver status** to request a fresh response immediately.

The panel displays driver details, pickup and delivery estimates, location, tracking and proof of delivery when Uber provides them. **Sandbox** identifies test deliveries. Use [Uber’s Robo Courier guide](https://developer.uber.com/docs/deliveries/guides/robocourier) for sandbox scenarios.

## Printing

Open **Order Desk → Print templates** in WordPress and select **Customer**, **Kitchen** or **Driver label**. Edit the title, header, footer, font size, margins, spacing and visible sections. The sample updates as you type. Use **Print sample** to check the layout without recording an order print. Save each template before switching to another.

The customer receipt shows item prices and totals. The kitchen ticket emphasizes quantities, modifiers, ready time and notes. The driver label highlights the destination and includes an optional Code 128 barcode for printable ASCII order numbers up to 24 characters.

Choose 58, 80 or 100 mm stock or A4. For a 100 mm driver label use 100 × 150 mm stock. Select the corresponding roll width in the printer dialog for thermal receipts. Branch settings override the default paper size, and a user’s manual print preference takes priority over both.

Choose **Kitchen**, **Customer** or **Driver label** in the order panel. Match the printer’s paper size to the selected layout. Manual printouts use the device time zone. Automatic kitchen tickets use the WordPress time zone.

Automatic printing is disabled by default. Enable it in **General** and for the selected branch. Generate a branch key and copy it when displayed. Download the current Windows agent from **Branches and printers** to apply the kitchen template’s font, margins and spacing, then run it in Windows PowerShell with the branch ID, endpoint and installed printer name.

```powershell
.\printer.ps1 -Endpoint "https://example.com/wp-json/order-desk/v1/print" -Branch "main" -Printer "Kitchen"
```

Enter the key when prompted and keep the agent running. Use HTTPS for remote endpoints. Orders entering **Processing** or **On hold** are queued once. If a job remains claimed after a connection loss, check the physical ticket before reprinting.

## Development

The plugin source is in [order-desk/](order-desk/). Each version is tagged independently. The [release assets](https://github.com/trisha918/order-desk-woocomerce-uberdirect/releases) contain the installable ZIPs.

Developed by **Mohammad Mohseni** for [Unlimited Exposure](https://unlimitedexposure.com/). Contact [3sha.org@gmail.com](mailto:3sha.org@gmail.com).
