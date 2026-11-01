<html><body style="font-family: sans-serif">
<h1>Healthlink Official Summary {{ $year }}</h1>
<p>Generated: {{ date('Y-m-d H:i') }} | Official (PHN-received) households: {{ $households->count() }}</p>
<table border="1" cellpadding="4" cellspacing="0" width="100%">
<tr><th>Household</th><th>Household No.</th><th>Purok</th><th>Water</th><th>Barangay</th></tr>
@foreach($households as $h)
<tr><td>{{ $h->household_name }}</td><td>{{ $h->household_no }}</td><td>{{ $h->purok }}</td><td>{{ $h->water_sanitation }}</td><td>{{ $h->barangay?->name }}</td></tr>
@endforeach
</table>
</body></html>
