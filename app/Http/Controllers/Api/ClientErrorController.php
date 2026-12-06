<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Crash reports from the mobile app, kept with server incidents. */
class ClientErrorController extends Controller
{
    public function store(Request $request, IncidentService $incidents): JsonResponse
    {
        $data = $request->validate([
            'platform' => ['required', 'in:android,ios'],
            'app_version' => ['required', 'string', 'max:40'],
            'error' => ['required', 'string', 'max:300'],
            'stack' => ['nullable', 'string', 'max:4000'],
            'fatal' => ['sometimes', 'boolean'],
        ]);
        // Fingerprint on the error type and top frames only: messages vary
        // (ids, values) while the bug is the same.
        $frames = implode('|', array_slice(explode("\n", $data['stack'] ?? ''), 0, 3));
        $title = 'Mobile: '.mb_substr(strtok($data['error'], ':') ?: $data['error'], 0, 120);
        $incidents->record(
            'mobile_error',
            ($data['fatal'] ?? false) ? 'critical' : 'error',
            $title,
            $data['error'],
            ['platform' => $data['platform'], 'appVersion' => $data['app_version'], 'userId' => $request->user()->id, 'stack' => $data['stack'] ?? null],
            hash('sha256', 'mobile|'.$data['platform'].'|'.$title.'|'.$frames),
        );

        return response()->json(status: 202);
    }
}
