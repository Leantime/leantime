{{--
    The files of a to-do, as a section of the to-do window: a row per file, and a link that opens
    the place to add or drop files.
    Uploads and deletes use the same endpoints as files::submodules.showAll.
--}}
@php
    $canUploadFiles = can('files.upload', (int) $ticket->projectId);
    $canDeleteFiles = can('files.delete', (int) $ticket->projectId);
@endphp
<x-global::elements.card class="lt-todo-files" id="todo-files" data-todo-section="files"
    data-todo-upload="{{ $canUploadFiles ? BASE_URL.'/api/files?module=ticket&moduleId='.$ticket->id : '' }}"
    data-todo-upload-max="{{ \Leantime\Core\Files\FileManager::getMaximumFileUploadSize() }}">
    <x-slot:title><i class="fa fa-paperclip" aria-hidden="true"></i> {{ __('tabs.files') }}</x-slot:title>
    @if (! empty($files))
        <x-slot:header><x-global::elements.badge count>{{ count($files) }}</x-global::elements.badge></x-slot:header>
        <ul class="lt-list">
            @foreach ($files as $file)
                @php
                    $fileUrl = BASE_URL.'/files/get?'.http_build_query(['module' => $file['module'], 'encName' => $file['encName'], 'ext' => $file['extension'], 'realName' => $file['realName']]);
                @endphp
                <x-global::elements.list-item>
                    <x-slot:title><a href="{{ $fileUrl }}" target="_blank" rel="noopener" title="{{ $file['firstname'] }} {{ $file['lastname'] }} · {{ format($file['date'])->date() }}">{{ \Leantime\Core\Files\FileManager::displayName((string) $file['realName'], (string) $file['extension']) }}</a></x-slot:title>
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
            <x-global::forms.button inputType="button" contentRole="link" class="lt-todo-link" leadingVisual="fa-solid fa-plus" aria-expanded="false" aria-controls="todo-upload" data-todo-toggle-upload>{{ __('todo_window.add_file') }}</x-global::forms.button>
            <div class="lt-todo-upload-area" id="todo-upload" hidden>
                <x-global::forms.button inputType="button" contentRole="default" scale="s" data-todo-add-file>{{ strip_tags(__('buttons.select_file')) }}</x-global::forms.button>
                <span class="lt-list-item-meta">{{ __('todo_window.drop_here') }}</span>
                <span class="lt-todo-capture">
                    <x-global::forms.button inputType="button" contentRole="link" class="lt-todo-link" data-todo-capture="Webcam">{!! __('label.webcam') !!}</x-global::forms.button>
                    <x-global::forms.button inputType="button" contentRole="link" class="lt-todo-link" data-todo-capture="ScreenCapture">{!! __('label.screen_recording') !!}</x-global::forms.button>
                    <x-global::forms.button inputType="button" contentRole="link" class="lt-todo-link" data-todo-capture="" hidden>{{ __('links.cancel') }}</x-global::forms.button>
                </span>
                <div data-todo-capture-area></div>
                <div data-todo-upload-progress></div>
                <div class="lt-list-item-meta" role="status" data-todo-upload-error></div>
            </div>
        </div>
    @elseif (empty($files))
        <span class="lt-list-item-meta">{{ __('text.no_files') }}</span>
    @endif
</x-global::elements.card>
