@php($colors = ['undecided'=>'secondary','not_required'=>'secondary','pending'=>'warning','received'=>'success'])
@php($labels = ['undecided'=>'Under Review','not_required'=>'Not Required','pending'=>'Payment Pending','received'=>'Payment Received'])
<span class="badge text-bg-{{ $colors[$status] ?? 'secondary' }}">{{ $labels[$status] ?? str($status)->replace('_', ' ')->title() }}</span>
