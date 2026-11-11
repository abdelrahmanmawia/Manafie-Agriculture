@php
    $unitTypeLabels = [
        'kg' => 'kg', 'tonnes' => 'tonnes', 'liters' => 'L', 'meters' => 'm',
        'units' => 'unités', 'boxes' => 'boîtes', 'bags' => 'sacs', 'rolls' => 'rouleaux',
    ];
    $cell = 'padding: 6px; border: 1px solid #000;';
    $head = 'padding: 6px; border: 1px solid #000; background-color: #e2efda; font-weight: bold;';
    $num = fn ($v, $d = 2) => number_format((float) $v, $d, ',', ' ');
    $executed = $ordre->statut === 'execute';
@endphp
{{-- The order handed to the operator: where, what, how much; signed by the technicien and the
     operator. Once executed it also carries the quantities really used. --}}
<div style="font-family: DejaVu Sans, sans-serif; font-size: 11px;">
<table style="width: 100%; border-collapse: collapse;">
    <tr>
        <td style="{{ $cell }} font-size: 14px; font-weight: bold; width: 30%;">{{ $farm->name ?? '' }}</td>
        <td style="{{ $cell }} font-size: 17px; font-weight: bold; text-align: center;">ORDRE DE {{ mb_strtoupper($type) }}</td>
        <td style="{{ $cell }} width: 22%; text-align: right;">
            <b style="font-size: 13px;">{{ $numero }}</b><br>
            <span style="font-size: 9px;">Imprimé le {{ $generatedAt->format('d/m/Y H:i') }}</span>
        </td>
    </tr>
</table>

<table style="width: 100%; border-collapse: collapse; margin-top: 10px;">
    <tr>
        <td style="{{ $head }} width: 20%;">Date prévue</td>
        <td style="{{ $cell }} width: 30%;">{{ $ordre->date_prevue->format('d/m/Y') }}</td>
        <td style="{{ $head }} width: 20%;">Date d'exécution</td>
        <td style="{{ $cell }}">{{ $ordre->date_execution?->format('d/m/Y') ?? '____ / ____ / ________' }}</td>
    </tr>
    <tr>
        <td style="{{ $head }}">Zone</td>
        <td style="{{ $cell }}">{{ $zone }}</td>
        <td style="{{ $head }}">Surface à traiter</td>
        <td style="{{ $cell }}">{{ $num($ordre->surface_ha, 2) }} ha</td>
    </tr>
    @if ($ordre->cible || $ordre->stade || $ordre->methode || $ordre->bouillie_l_ha)
        <tr>
            <td style="{{ $head }}">Cible</td>
            <td style="{{ $cell }}">{{ $ordre->cible ?? '—' }}</td>
            <td style="{{ $head }}">Stade</td>
            <td style="{{ $cell }}">{{ $ordre->stade ?? '—' }}</td>
        </tr>
        <tr>
            <td style="{{ $head }}">Méthode</td>
            <td style="{{ $cell }}">{{ $ordre->methode ?? '—' }}</td>
            <td style="{{ $head }}">Bouillie</td>
            <td style="{{ $cell }}">{{ $ordre->bouillie_l_ha ? $num($ordre->bouillie_l_ha, 0).' L/ha — '.$num($ordre->bouillie_l_ha * $ordre->surface_ha, 0).' L au total' : '—' }}</td>
        </tr>
    @endif
</table>

<table style="width: 100%; border-collapse: collapse; margin-top: 10px;">
    <thead>
    <tr>
        <th style="{{ $head }} text-align: left;">Produit</th>
        <th style="{{ $head }} text-align: left;">Matière active</th>
        <th style="{{ $head }}">Dose</th>
        <th style="{{ $head }}">Quantité prévue</th>
        <th style="{{ $head }}">Quantité utilisée</th>
        <th style="{{ $head }}">DAR (j)</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($ordre->produits as $ligne)
        @php $unite = $unitTypeLabels[$ligne->product?->unit_type] ?? $ligne->product?->unit_type; @endphp
        <tr>
            <td style="{{ $cell }}">{{ $ligne->product?->name }}</td>
            <td style="{{ $cell }}">{{ $ligne->product?->matiere_active }}</td>
            <td style="{{ $cell }} text-align: right;">{{ rtrim(rtrim($num($ligne->dose, 3), '0'), ',') }} {{ $unite }} {{ $unites[$ligne->dose_unite] ?? '' }}</td>
            <td style="{{ $cell }} text-align: right;">{{ $num($ligne->quantite_prevue) }} {{ $unite }}</td>
            <td style="{{ $cell }} text-align: right; height: 20px;">{{ $executed ? $num($ligne->quantite_reelle).' '.$unite : '' }}</td>
            <td style="{{ $cell }} text-align: center;">{{ $ligne->dar_jours ?: '' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

@if ($recolte)
    <p style="margin-top: 8px; padding: 6px; border: 1px solid #c00; color: #c00; font-weight: bold;">
        Récolte interdite sur cette zone avant le {{ $recolte->format('d/m/Y') }}.
    </p>
@endif

@if ($ordre->observations)
    <p style="margin-top: 8px;"><b>Observations :</b> {{ $ordre->observations }}</p>
@endif

<table style="width: 100%; border-collapse: collapse; margin-top: 18px;">
    <tr>
        <td style="{{ $head }} width: 50%;">Responsable technique</td>
        <td style="{{ $head }}">Opérateur</td>
    </tr>
    <tr>
        <td style="{{ $cell }} height: 60px; vertical-align: top;">{{ $ordre->responsable?->name }}<br><br><span style="font-size: 9px;">Signature :</span></td>
        <td style="{{ $cell }} vertical-align: top;">{{ $ordre->operateur?->full_name ?? '' }}<br><br><span style="font-size: 9px;">Signature :</span></td>
    </tr>
</table>
</div>
