<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class ChatAttachment
{
    public const TYPES = ['audio', 'video', 'file'];

    private const FORMATS = [
        'audio' => [
            'mp3' => ['audio/mpeg', 'audio/mp3'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
            'aac' => ['audio/aac', 'audio/x-aac', 'audio/x-hx-aac-adts'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
            'ogg' => ['audio/ogg', 'application/ogg'],
            'opus' => ['audio/ogg', 'application/ogg', 'audio/opus'],
            'flac' => ['audio/flac', 'audio/x-flac'],
        ],
        'video' => [
            'mp4' => ['video/mp4'],
            'm4v' => ['video/mp4', 'video/x-m4v'],
            'mov' => ['video/quicktime'],
            'webm' => ['video/webm'],
        ],
        'file' => [
            'pdf' => ['application/pdf'],
            'txt' => ['text/plain'],
            'csv' => ['text/csv', 'text/plain'],
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            'doc' => ['application/msword', 'application/x-ole-storage'],
            'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage'],
            'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        ],
    ];

    public static function name(UploadedFile $file, string $type): string
    {
        $name = trim($file->getClientOriginalName());
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if (! in_array($mime, self::FORMATS[$type][$extension] ?? [], true)
            || ! $file->getSize() || strlen($name) > 220 || str_starts_with($name, '.')
            || preg_match('/[\p{C}<>:"\/\\\\|?*]/u', $name) !== 0) {
            throw ValidationException::withMessages(['attachment' => 'Invalid file name or format.']);
        }

        return $name;
    }
}
