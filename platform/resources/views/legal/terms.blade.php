@extends('legal.layout')
@section('title', 'Terms of Service')
@section('description', 'Terms for using the hosted AI Sales System merchant dashboard and messaging integrations.')
@section('content')
<h1>Terms of Service</h1>
<p class="updated">Last updated: 25 December 2026</p>

<p>These terms apply to the hosted AI Sales System service. The open-source software itself is provided under the license in its repository; a self-hosted deployment is operated by the person or organization running it.</p>

<h2>The service</h2>
<p>AI Sales System helps a merchant manage products and customer conversations and can generate AI-assisted replies for a website widget and a connected Facebook Page. The merchant remains responsible for its products, prices, availability, delivery, payment, customer service, and orders.</p>

<h2>Merchant responsibilities</h2>
<ul>
<li>Provide accurate account, catalog, price, availability, delivery, and payment information.</li>
<li>Connect only websites, Facebook Pages, tokens, and AI keys you are authorized to use.</li>
<li>Review AI-assisted conversations and orders; do not rely on an AI reply as a substitute for merchant confirmation where confirmation is required.</li>
<li>Comply with applicable law and with Meta Platform Terms and Messenger policies when using Messenger.</li>
<li>Do not use the service for spam, deception, unlawful goods or services, harassment, or unauthorized access to another merchant's data.</li>
<li>Keep account credentials and integration secrets confidential and rotate them if compromised.</li>
</ul>

<h2>Customer messages and orders</h2>
<p>AI replies are generated from merchant-provided information and may still be incomplete or wrong. Application-calculated prices and charges and explicit confirmation steps control an order. A merchant may cancel or correct an order according to its own customer policy and applicable law.</p>

<h2>Availability and changes</h2>
<p>The service is provided on an “as is” and “as available” basis without a guarantee of uninterrupted operation. Features may change, be suspended for security or abuse prevention, or be discontinued. Reasonable efforts will be made to avoid data loss, but merchants should keep their own business records.</p>

<h2>Account restriction</h2>
<p>Access may be restricted or removed for misuse, security risk, non-payment where a paid arrangement exists, or violation of these terms or a connected platform's rules.</p>

<h2>Liability</h2>
<p>To the extent permitted by law, the project operator is not liable for indirect or consequential loss, lost profits, or losses caused by incorrect merchant data, third-party platform outages, AI output, or a merchant's fulfilment and payment decisions.</p>

<h2>Privacy and deletion</h2>
<p>Use of the service is also subject to the <a href="{{ route('legal.privacy') }}">Privacy Policy</a>. Deletion requests follow the <a href="{{ route('legal.data-deletion') }}">Data Deletion instructions</a>.</p>

<h2>Contact</h2>
<p>Questions about these terms: <a href="https://topukhan.pro.bd">topukhan.pro.bd</a>.</p>
@endsection
