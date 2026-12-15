@php
    $logoFile = public_path('logo.jpeg');
    $logoBase64 = null;
    if (is_file($logoFile)) {
        $logoBase64 = 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($logoFile));
    }
@endphp
<table class="letterhead">
    <tr>
        <td class="letterhead-logo">
            @if($logoBase64)
                <img src="{{ $logoBase64 }}" alt="Jamefrey">
            @endif
        </td>
        <td class="letterhead-details">
            @if($company)
                <div class="letterhead-name">{{ $company->name }}</div>
                @if($company->address)
                    <div>{{ $company->address }}</div>
                @endif
                @if($company->phone)
                    <div>Phone: {{ $company->phone }}</div>
                @endif
                @if($company->email)
                    <div>Email: {{ $company->email }}</div>
                @endif
            @endif
        </td>
    </tr>
</table>
<table class="letterhead-rule">
    <tr>
        <td></td>
    </tr>
</table>
