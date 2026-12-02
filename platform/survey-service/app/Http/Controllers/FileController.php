<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\Survey;
use App\Models\SurveyFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FileController extends Controller
{
    use FindsSurveys;

    /** 管理端下载答卷附件（鉴权：本企业 + 能管理该问卷） */
    public function download(Request $request, string $fileId): StreamedResponse
    {
        $file = SurveyFile::query()->where('file_id', $fileId)->where('company_id', $this->companyId($request))->first();
        if ($file === null) {
            throw new NotFoundHttpException('文件不存在');
        }
        $survey = Survey::query()->where('company_id', $file->company_id)->find($file->survey_id);
        if ($survey === null || ! $this->canManage($request, $survey)) {
            throw new NotFoundHttpException('文件不存在');
        }
        $disk = Storage::disk(config('survey.disk'));
        if (! $disk->exists($file->path)) {
            throw new NotFoundHttpException('文件已丢失');
        }
        $inline = $request->boolean('inline') && str_starts_with((string) $file->mime, 'image/');

        return $disk->response($file->path, $file->name, [
            'Content-Type' => $file->mime ?: 'application/octet-stream',
        ], $inline ? 'inline' : 'attachment');
    }
}
