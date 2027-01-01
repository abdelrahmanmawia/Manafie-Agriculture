<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** The activity log with the page's filters (JournalActiviteController::export()). */
class JournalActiviteExport implements FromArray, ShouldAutoSize, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private array $lignes) {}

    public function array(): array
    {
        return array_map(fn ($l) => [
            $l['date'], $l['heure'], $l['compte'], $l['role'], $l['ferme'], $l['type_label'], $l['libelle'],
            $l['resultat_label'], $l['alerte'] ? 'oui' : '', $l['appareil'], $l['ip'], $l['email'],
        ], $this->lignes);
    }

    public function headings(): array
    {
        return ['Date', 'Heure', 'Compte', 'Rôle', 'Ferme', 'Type', 'Quoi', 'Résultat', 'Alerte', 'Appareil', 'IP', 'E-mail saisi'];
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }

    public function title(): string
    {
        return 'JOURNAL';
    }
}
