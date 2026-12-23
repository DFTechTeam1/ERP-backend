<?php

namespace Modules\Production\Observers;

use Illuminate\Support\Facades\Auth;
use Modules\Production\Models\ProjectLead;

class ProjectLeadObserver
{
    /**
     * Handle the ProjectLead "created" event.
     */
    public function created(ProjectLead $projectlead): void
    {
        //
    }

    /**
     * Handle the ProjectLead "updated" event.
     */
    public function updated(ProjectLead $projectlead): void
    {
        //
    }

    /**
     * Handle the ProjectLead "deleted" event.
     */
    public function deleted(ProjectLead $projectlead): void
    {
        //
    }

    /**
     * Handle the ProjectLead "restored" event.
     */
    public function restored(ProjectLead $projectlead): void
    {
        //
    }

    /**
     * Handle the ProjectLead "force deleted" event.
     */
    public function forceDeleted(ProjectLead $projectlead): void
    {
        //
    }
}
