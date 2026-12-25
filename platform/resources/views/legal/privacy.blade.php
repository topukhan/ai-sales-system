@extends('legal.layout')
@section('title', 'Privacy Policy')
@section('description', 'How AI Sales System collects, uses, stores, and deletes merchant and customer data.')
@section('content')
<h1>Privacy Policy</h1>
<p class="updated">Last updated: 25 December 2026</p>

<p>AI Sales System is an open-source AI sales assistant that a merchant can connect to a website chat widget and a Facebook Page. This policy describes the hosted service operated for that project. A merchant who self-hosts the software is responsible for that deployment and its own privacy notice.</p>

<h2>Data we process</h2>
<ul>
<li><strong>Merchant account data:</strong> name, email address, password hash, merchant/shop details, team membership, products, prices, availability, delivery and payment settings, and integration settings.</li>
<li><strong>Customer conversation data:</strong> messages sent through the website widget or Facebook Messenger, the channel and conversation identifiers needed to reply, message timestamps, delivery status, and merchant replies.</li>
<li><strong>Order data:</strong> items, quantities, prices and charges calculated by the system, order status, and any customer details the merchant or customer provides for an order.</li>
<li><strong>Integration secrets:</strong> a merchant may provide a Facebook Page access token and an optional AI provider API key. These are stored encrypted, are never shown back in the dashboard, and are used only to operate the merchant's connected integration.</li>
<li><strong>Technical and security data:</strong> IP address, browser/device information sent by the client, request logs, rate-limit records, and audit events needed to secure and operate the service.</li>
</ul>

<h2>How data is used</h2>
<p>Data is used to provide the merchant dashboard, receive and answer customer messages, ground AI replies in the merchant's own catalog and settings, manage conversations and orders, prevent abuse, diagnose failures, and maintain security. Customer messages are not sold and are not used to advertise to customers.</p>

<h2>Facebook Messenger</h2>
<p>When a merchant connects a Facebook Page, the service receives Messenger webhook events for that Page, stores the conversation so the merchant can view and reply to it, and sends replies through Meta's Messenger Platform. The Page access token is used only for the connected Page. Disconnecting the Page in the dashboard stops the service from using that connection; previously stored conversations remain until deleted under the process below.</p>

<h2>AI processing</h2>
<p>To generate a reply, the relevant customer message and merchant catalog/settings may be sent to the configured AI provider. The merchant may provide its own AI provider key. AI output is constrained by application rules: prices, availability, charges, and order state are controlled by the application and merchant data, not invented by the AI.</p>

<h2>Sharing</h2>
<p>Data is shared only with service providers needed to run the system, such as hosting, database, email, Meta/Facebook for Messenger delivery, and the configured AI provider for reply generation. A merchant can access data belonging to that merchant's account; tenant isolation is enforced by the application.</p>

<h2>Retention and deletion</h2>
<p>Merchant, conversation, and order data is retained while the merchant account or connection remains active, unless a shorter period is required by law or the data is deleted earlier on request. Backup copies are removed through the normal backup rotation. See the <a href="{{ route('legal.data-deletion') }}">Data Deletion instructions</a>.</p>

<h2>Security</h2>
<p>Passwords are hashed. Merchant integration secrets are encrypted at rest. Access is tenant-scoped, webhook signatures are verified, and rate limits and audit logs are used to reduce abuse. No internet service can guarantee absolute security.</p>

<h2>Your choices</h2>
<p>Merchants can update their catalog and settings, disconnect integrations, rotate or remove stored integration secrets, and request account/data deletion. Customers can ask the merchant they contacted, or contact the project through the link below, to request deletion of their conversation data.</p>

<h2>Changes and contact</h2>
<p>This policy may be updated when the service changes; the date above will change. Questions or privacy requests: <a href="https://topukhan.pro.bd">topukhan.pro.bd</a>.</p>
@endsection
