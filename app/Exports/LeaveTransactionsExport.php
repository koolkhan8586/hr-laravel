<?php

namespace App\Exports;

use App\Models\LeaveTransaction;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class LeaveTransactionsExport implements FromCollection, WithHeadings, WithMapping
{
    public function __construct(private array $filters = [])
    {
    }

    /**
     * One query for the report page and the Excel export, so the file always
     * holds exactly what the filtered page shows.
     */
    public static function filtered(array $filters)
    {
        return LeaveTransaction::query()
            ->when(!empty($filters['user_id']), fn ($q) => $q->where('user_id', (int) $filters['user_id']))
            ->when(!empty($filters['month']), fn ($q) => $q->whereMonth('created_at', (int) $filters['month']))
            ->when(!empty($filters['year']), fn ($q) => $q->whereYear('created_at', (int) $filters['year']))
            ->latest();
    }

    public function collection()
    {
        return self::filtered($this->filters)
            ->with(['user', 'leave', 'processor'])
            ->get();
    }

    public function headings(): array
    {
        return [
            'Employee Name',
            'Leave Type',
            'Leave Date',
            'Charged By',
            'Days Deducted',
            'Balance Before',
            'Balance After',
            'Action',
            'Date'
        ];
    }

    public function map($transaction): array
    {
        return [
            $transaction->user->name,
            $transaction->leave->type ?? '',
            $transaction->leave?->start_date?->format('Y-m-d') ?? '',
            $transaction->leave?->isAutoCharged()
                ? 'System - '.$transaction->leave->autoReasonLabel()
                : ($transaction->processor->name ?? ''),
            $transaction->days,
            $transaction->balance_before,
            $transaction->balance_after,
            ucfirst($transaction->action),
            $transaction->created_at->format('Y-m-d H:i'),
        ];
    }
}

