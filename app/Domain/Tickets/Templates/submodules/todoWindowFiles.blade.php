{{--
    The files of a to-do, as a section of the to-do window: a row per file, and one place to add or drop
    files. Uploads and deletes use the same endpoints as files::submodules.showAll.
--}}
@php
    $canUploadFiles = can('files.upload', (int) $ticket->projectId);
    $canDeleteFiles = can('files.delete', (int) $ticket->projectId);
    $fileIcon = fn (string $extension) => match (true) {
        in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'avif'], true) => ['fa fa-file-image', 'info'],
        in_array($extension, ['xls', 'xlsx', 'csv', 'ods', 'numbers'], true) => ['fa fa-file-excel', 'success'],
        in_array($extension, ['doc', 'docx', 'odt', 'txt', 'md', 'rtf', 'pages'], true) => ['fa fa-file-lines', 'info'],
        in_array($extension, ['ppt', 'pptx', 'odp', 'key'], true) => ['fa fa-file-powerpoint', 'warning'],
        in_array($extension, ['mp4', 'mov', 'webm', 'avi'], true) => ['fa fa-file-video', 'accent'],
        in_array($extension, ['zip', 'gz', 'rar', '7z'], true) => ['fa fa-file-zipper', 'default'],
        $extension === 'pdf' => ['fa fa-file-pdf', 'danger'],
        default => ['fa fa-file', 'default'],
    };
@endphp
<x-global::elements.card class="lt-todo-files" :title="__('tabs.files')" id="todo-files" data-todo-section="files"
    data-todo-upload="{{ $canUploadFiles ? BASE_URL.'/api/files?module=ticket&moduleId='.$ticket->id : '' }}"
    data-todo-upload-max="{{ \Leantime\Core\Files\FileManager::getMaximumFileUploadSize() }}">
    @if (! empty($files))
        <x-slot:header><x-global::elements.badge count>{{ count($files) }}</x-global::elements.badge></x-slot:header>
        <ul class="lt-list">
            @foreach ($files as $file)
                @php
                    [$icon, $tone] = $fileIcon(strtolower((string) $file['extension']));
                    $fileUrl = BASE_URL.'/files/get?'.http_build_query(['module' => $file['module'], 'encName' => $file['encName'], 'ext' => $file['extension'], 'realName' => $file['realName']]);
                @endphp
                <x-global::elements.list-item lead="tile" :icon="$icon" :tone="$tone">
                    <x-slot:title><a href="{{ $fileUrl }}" target="_blank" rel="noopener">{{ \Leantime\Core\Files\FileManager::displayName((string) $file['realName'], (string) $file['extension']) }}</a></x-slot:title>
                    {{ $file['firstname'] }} {{ $file['lastname'] }} · {{ format($file['date'])->date() }}
                    <x-slot:trailing>
                        <x-global::actions.dropdown floating keyboard>
                            <li><a href="{{ $fileUrl }}" target="_blank" rel="noopener">{{ strip_tags(__('links.download')) }}</a></li>
                            @if ($file['userId'] == session('userdata.id') || $canDeleteFiles)
                                <li><a href="javascript:void(0);" class="delete" data-lt-permitted data-todo-delete-file="{{ $file['id'] }}" data-confirm="{{ __('text.confirm_delete') }}"><i class="fa fa-trash" aria-hidden="true"></i> {{ strip_tags(__('links.delete')) }}</a></li>
                            @endif
                        </x-global::actions.dropdown>
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @endforeach
        </ul>
    @endif

    @if ($canUploadFiles)
        <div class="lt-todo-upload" data-lt-permitted>
            <input type="file" multiple hidden data-todo-file-input />
            <a href="javascript:void(0);" role="button" data-todo-add-file><i class="fa-solid fa-plus" aria-hidden="true"></i> {{ __('todo_window.add_file') }}</a>
            <span class="lt-list-item-meta">{{ __('todo_window.drop_here') }}</span>
            <span class="lt-todo-capture">
                <a href="javascript:void(0);" role="button" data-todo-capture="Webcam">{!! __('label.webcam') !!}</a>
                <a href="javascript:void(0);" role="button" data-todo-capture="ScreenCapture">{!! __('label.screen_recording') !!}</a>
                <a href="javascript:void(0);" role="button" data-todo-capture="" hidden>{{ __('links.cancel') }}</a>
            </span>
            <div data-todo-capture-area></div>
            <div data-todo-upload-progress></div>
            <div class="lt-list-item-meta" role="status" data-todo-upload-error></div>
        </div>
    @elseif (empty($files))
        <span class="lt-list-item-meta">{{ __('text.no_files') }}</span>
    @endif
</x-global::elements.card>
