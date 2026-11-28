@extends('layouts.app')

@section('title', 'Edit Email Template')

@push('head')
    @vite(['resources/js/reach-editor/main.ts'])
    <style>
        .reach-editor-shell {
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            overflow: hidden;
            background: #fff;
            height: calc(100vh - 180px);
            min-height: 680px;
        }
        .reach-editor-shell #mc-editor-root {
            height: 100%;
        }
    </style>
@endpush

@section('content')
<div class="space-y-4 w-full">
    <div class="flex items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Edit template</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Design the email visually and save it. Personalization tags such as <code class="bg-gray-100 px-1 rounded">@{{member_first_name}}</code>, <code class="bg-gray-100 px-1 rounded">@{{gym_name}}</code>, and <code class="bg-gray-100 px-1 rounded">@{{membership_end_date}}</code> stay available while you edit.
            </p>
        </div>

        <a href="{{ route('reach.templates.index') }}" class="btn btn-secondary">Back to templates</a>
    </div>

    <div class="reach-editor-shell">
        <div id="mc-editor-root"></div>
    </div>

    <div class="text-xs text-gray-500 dark:text-gray-400">Template ID: {{ $template->uuid }}</div>
</div>

<script @cspNonce type="application/json" id="reach-editor-props">@json($editorProps)</script>
@endsection
