<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\FileStorageService;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileStreamController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
    ) {}

    public function societyLogo(Society $society): StreamedResponse
    {
        if (! $society->logo_path) {
            abort(404);
        }

        return $this->fileStorage->streamFile($society->logo_path, false);
    }
}
