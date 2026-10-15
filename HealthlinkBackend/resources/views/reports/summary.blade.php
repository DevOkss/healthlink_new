<html><body style="font-family: sans-serif">
<h1>Healthlink Official Summary {{ $year }}</h1>
<p>Generated: {{ date('Y-m-d H:i') }} | Official (PHN-received) families: {{ $families->count() }}</p>
<table border="1" cellpadding="4" cellspacing="0" width="100%">
<tr><th>Family</th><th>Purok</th><th>Water</th><th>Barangay</th></tr>
@foreach($families as $f)
<tr><td>{{ $f->family_name }}</td><td>{{ $f->purok }}</td><td>{{ $f->water_sanitation }}</td><td>{{ $f->barangay?->name }}</td></tr>
@endforeach
</table>
</body></html>
