@extends('legal.layout')
@section('title', 'Data Deletion Instructions')
@section('description', 'How merchants and customers can request deletion of AI Sales System account, conversation, and integration data.')
@section('content')
<h1>Data Deletion Instructions</h1>
<p class="updated">Last updated: 25 December 2026</p>

<h2>Disconnect a Facebook Page</h2>
<p>A merchant can stop Messenger processing at any time: sign in to the AI Sales System dashboard, open the Messenger section, and disconnect the Page or remove its stored Page access token. Disconnecting stops future use of that connection. It does not by itself delete historical conversations or orders.</p>

<h2>Request deletion</h2>
<p>To request deletion of a merchant account, stored integration secrets, customer conversations, or related order data, contact the project through <a href="https://topukhan.pro.bd">topukhan.pro.bd</a> with the subject “AI Sales System data deletion” and include:</p>
<ul>
<li>for a merchant: the account email address and merchant/shop name;</li>
<li>for a Facebook customer: the Facebook Page name and enough detail to identify the conversation, without sending a password or access token;</li>
<li>whether the request covers only conversations, only integration secrets, or the full merchant account.</li>
</ul>
<p>Identity or account ownership may need to be verified before deletion so one person cannot delete another person's data. Never send a Facebook password, Page access token, AI API key, or other secret in a deletion request.</p>

<h2>What is deleted</h2>
<p>After verification, the requested account data, stored integration secrets, conversations, messages, and related records are deleted from the active service, except records that must be retained for legal, security, fraud-prevention, or accounting reasons. Backup copies are removed through the normal backup rotation. Deleting data from AI Sales System does not delete messages from Facebook/Messenger itself; customers can also delete their Messenger conversation in Messenger and merchants can manage Page data in Meta's tools.</p>

<h2>Confirmation</h2>
<p>A confirmation is sent through the contact channel used for the request after the deletion is completed or if additional verification is required.</p>
@endsection
