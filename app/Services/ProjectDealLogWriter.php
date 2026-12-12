<?php

namespace App\Services;

use Modules\Production\Models\ProjectDeal;

class ProjectDealLogWriter
{
    private ?string $logName = null;

    public function setLogName(string $name)
    {
        $this->logName = $name;
    }

    protected function getQuotationDownloadText(array $params): string
    {
        return 'Quotation '.$params[0].' has been downloaded';
    }

    protected function formatKeyword(string $type): string
    {
        return ucfirst(str_replace('_', '', ucwords($type, '_')));
    }

    public function write(string $type, ProjectDeal $projectDeal, ?array $params = [])
    {
        $keyword = $this->formatKeyword($type);
        $function = "get{$keyword}";
        $description = $function($params);

        $query = activity($this->logName);
    }
}
