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

Deploy the migrations and updated web and queue workers before setting `ONLINE_SALES_CREW_FULFILLMENT=true`. Keep the flag disabled during a rolling deployment. Drain or stop older workers and reconcile in-flight shipments before enabling it. Existing orders keep their legacy payment and shipment workflow.

New online orders move from `unpaid` to `pending` after payment and to `processing` after shipment creation. Crew can claim and allocate up to 10 orders per batch. Biteship receives `delivery_type: now`, so pickup may start before packing is complete. Use an asynchronous queue with a running worker; its retry/visibility timeout must exceed the batch job's 480-second timeout.

Active crew members can open the incoming order dashboard at `/crew`. The table shows unassigned pending orders and their own pending or processing orders. Select only orders marked Ready for bulk allocation.

Bulk shipping labels require a Biteship Grow plan or higher and live orders. Set `BITESHIP_LABEL_HOSTS` to the verified comma-separated hostnames or parent domains used by Biteship's label URLs. The default trusts `biteship.com` and its subdomains. The label API is asynchronous; crew can reopen batches and retry failed label generation.

If a shipment outcome is unknown, stop the relevant worker and reconcile the order in the admin online-sales order details before retrying. Do not mark a shipment as absent until Biteship confirms it does not exist. Coordinate the new `unpaid` customer API status with external consumers before enabling the flag.

### Issues

If you come across any issues please [report them here](https://github.com/rappasoft/laravel-boilerplate/issues).

### Contributing

Thank you for considering contributing to the Laravel Boilerplate project! Please feel free to make any pull requests, or e-mail me a feature request you would like to see in the future to Anthony Rappa at rappa819@gmail.com.

### Security Vulnerabilities

If you discover a security vulnerability within this boilerplate, please send an e-mail to Anthony Rappa at rappa819@gmail.com, or create a pull request if possible. All security vulnerabilities will be promptly addressed.

### License

MIT: [http://anthony.mit-license.org](http://anthony.mit-license.org)
