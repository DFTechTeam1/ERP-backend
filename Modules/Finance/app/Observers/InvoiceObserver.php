<?php

namespace Modules\Finance\Observers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Finance\Models\Invoice;

class InvoiceObserver
{
    /**
     * Handle the Invoice "created" event.
     */
    public function created(Invoice $invoice): void
    {
        if (! $invoice->load('projectDeal')) {
            $invoice->load('projectDeal:id,name,project_date');
        }

        activity()->performedOn($invoice)
            ->withProperties([
                'projectDealName' => $invoice->projectDeal->name,
                'projectDate' => $invoice->projectDeal->project_date,
            ])
            ->causedBy(Auth::user())
            ->createdAt(Carbon::now())
            ->log('Invoice has been created');
    }

    /**
     * Handle the Invoice "updated" event.
     */
    public function updated(Invoice $invoice): void
    {
        //
    }

    /**
     * Handle the Invoice "deleted" event.
     */
    public function deleted(Invoice $invoice): void
    {
        //
    }

    /**
     * Handle the Invoice "restored" event.
     */
    public function restored(Invoice $invoice): void
    {
        //
    }

    /**
     * Handle the Invoice "force deleted" event.
     */
    public function forceDeleted(Invoice $invoice): void
    {
        //
    }
}
