@extends('pdf.layouts.document')
@section('pdf-content')
@include('pdf.components.customer-summary')
@include('pdf.components.request-summary')
<div class="section">
    <h2 class="section-title">Payment Status / ચુકવણીની સ્થિતિ</h2>
    <p>{{ $document->content['payment_status'] }}</p>
</div>
@endsection
