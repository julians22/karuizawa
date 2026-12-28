## Laravel Boilerplate (Current: Laravel 10.*) ([Demo](https://demo.laravel-boilerplate.com))

[![Latest Stable Version](https://poser.pugx.org/rappasoft/laravel-boilerplate/v/stable)](https://packagist.org/packages/rappasoft/laravel-boilerplate)
[![Latest Unstable Version](https://poser.pugx.org/rappasoft/laravel-boilerplate/v/unstable)](https://packagist.org/packages/rappasoft/laravel-boilerplate) 
<br/>
[![Laravel](https://github.com/julians22/karuizawa/actions/workflows/laravel.yml/badge.svg)](https://github.com/julians22/karuizawa/actions/workflows/laravel.yml)
![Tests](https://github.com/rappasoft/laravel-boilerplate/workflows/Tests/badge.svg?branch=master)
<br/>
![GitHub contributors](https://img.shields.io/github/contributors/rappasoft/laravel-boilerplate.svg)
![GitHub stars](https://img.shields.io/github/stars/rappasoft/laravel-boilerplate.svg?style=social)

### Demo Credentials

**Admin:** admin@admin.com  
**Password:** secret

**User:** user@user.com  
**Password:** secret

### Official Documentation

[Click here for the official documentation](http://laravel-boilerplate.com)

### Slack Channel

Please join us in our Slack channel to get faster responses to your questions. Get your invite here: https://laravel-5-boilerplate.herokuapp.com

### Introduction

Laravel Boilerplate provides you with a massive head start on any size web application. Out of the box it has features like a backend built on CoreUI with Spatie/Permission authorization. It has a frontend scaffold built on Bootstrap 4. Other features such as Two Factor Authentication, User/Role management, searchable/sortable tables built on my [Laravel Livewire tables plugin](https://github.com/rappasoft/laravel-livewire-tables), user impersonation, timezone support, multi-lingual support with 20+ built in languages, demo mode, and much more.

### Crew online order fulfillment

Before deploying the single-order workflow, back up the database and suspend old web traffic and workers. Drain or resolve all old crew shipment and label jobs, including delayed and reserved jobs, without deleting unrelated queue entries. Reconcile all queued, sending, or unknown shipment outcomes using the old release. Verify no old batch jobs or requests can run, then deploy the updated code and run the migrations. The batch removal migration deletes batch history and cannot restore it on rollback; restore the backup if that history is needed. It refuses to remove unresolved shipment batches. Do not run old and new releases simultaneously.

After migration, restart the updated web processes and workers. Manual shipment processing does not use a queued job; other application jobs may still require workers. Configure the web server and PHP request timeout above the Biteship client's 30-second timeout. Keep `ONLINE_SALES_CREW_FULFILLMENT` disabled until the rollout is complete, and coordinate the new `unpaid` customer API status with external consumers.

New online orders move from `unpaid` to `pending` after payment and to `processing` after shipment creation. At `/crew`, an active crew member processes one eligible order at a time; processing assigns that crew member as PIC. Biteship receives `delivery_type: now`, so pickup may start before packing. Copy the Biteship order ID or waybill ID from the dashboard and print the label manually in Biteship. A waybill may arrive later through the Biteship webhook.

If processing is rejected, the assigned crew member can retry. If processing is interrupted or its outcome is unknown, do not retry blindly. Ensure the original web request cannot still create a shipment, verify the result with Biteship, and reconcile it in the admin online-sales order details. Do not mark a shipment as absent until Biteship confirms it does not exist.

### Admin manual shipment rollout

Before deploying the admin manual shipment workflow, stop old web traffic and workers and let all in-flight shipment requests finish. Old workers can create shipments without the new allocation reservation, so do not run old and new releases simultaneously. Inspect previously queued, reserved, failed, and interrupted legacy shipment jobs. Verify their outcomes in Biteship before manually processing any affected order. Old queued shipment jobs without a reservation are ignored by the new code; do not remove unrelated queue jobs. Resume traffic and workers only after this verification and deployment are complete.

Payment confirmation no longer queues legacy Biteship shipments. Admins can process paid eligible online orders individually from Online Sales Management, taking over PIC when needed. Initial Crew processing remains limited to eligible crew-fulfillment orders assigned to that member or unassigned. The existing allocation lock and admin reconciliation apply to both workflows.

Crew and admins can reprocess paid online orders with shipment status `courier_not_found`, including legacy orders. Reprocessing assigns the acting user as PIC and does not verify the old shipment with Biteship. A stale status can therefore create a duplicate shipment. The previous identifiers are recorded in shipment history; later webhooks for that ID cannot update the replacement shipment. Sending or unknown allocation outcomes remain blocked until an administrator reconciles them. For a cancelled shipment, contact the customer and process any refund manually in Midtrans.

### Issues

If you come across any issues please [report them here](https://github.com/rappasoft/laravel-boilerplate/issues).

### Contributing

Thank you for considering contributing to the Laravel Boilerplate project! Please feel free to make any pull requests, or e-mail me a feature request you would like to see in the future to Anthony Rappa at rappa819@gmail.com.

### Security Vulnerabilities

If you discover a security vulnerability within this boilerplate, please send an e-mail to Anthony Rappa at rappa819@gmail.com, or create a pull request if possible. All security vulnerabilities will be promptly addressed.

### License

MIT: [http://anthony.mit-license.org](http://anthony.mit-license.org)
