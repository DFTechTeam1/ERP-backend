<?php

namespace Modules\Production\Observers;

use App\Enums\Cache\CacheKey;
use App\Services\GeneralService;
use Modules\Production\Models\ProjectDeal;

class ProjectDealObserver
{
    /**
     * Handle the ProjectDeal "created" event.
     */
    public function created(ProjectDeal $projectdeal): void
    {
        //
    }

    public function creating(ProjectDeal $projectDeal): void
    {
        // get current identifier number from cache
        $currentIdentifier = (new GeneralService)->generateDealIdentifierNumber();
        $projectDeal->identifier_number = $currentIdentifier;

        // increase value of the identifier number
        (new GeneralService)->clearCache(cacheId: CacheKey::ProjectDealIdentifierNumber->value);
        $nextIdentifier = (int) $currentIdentifier + 1;
        // convert to sequence number
        $lengthOfSentence = strlen($nextIdentifier) < 4 ? 4 : strlen($nextIdentifier) + 1;
        $nextIdentifier = (new GeneralService)->generateSequenceNumber(number: $nextIdentifier, length: $lengthOfSentence);
        (new GeneralService)->storeCache(key: CacheKey::ProjectDealIdentifierNumber->value, value: $nextIdentifier, isForever: true);
    }

    /**
     * Handle the ProjectDeal "updated" event.
     */
    public function updated(ProjectDeal $projectdeal): void
    {
        //
    }

    /**
     * Handle the ProjectDeal "deleted" event.
     */
    public function deleted(ProjectDeal $projectdeal): void
    {
        //
    }

    /**
     * Handle the ProjectDeal "restored" event.
     */
    public function restored(ProjectDeal $projectdeal): void
    {
        //
    }

    /**
     * Handle the ProjectDeal "force deleted" event.
     */
    public function forceDeleted(ProjectDeal $projectdeal): void
    {
        //
    }
}
