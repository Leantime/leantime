@extends($layout)
@section('content')

@php
    $maxSize = \Leantime\Core\Files\FileManager::getMaximumFileUploadSize();
    $moduleId = session('currentProject');
    $openedAsPopup = request()->boolean('modalPopUp');
@endphp

<x-global::layout.page-header icon="fa fa-fw fa-file" :eyebrow="session('currentProjectName')">
    {!! __('headlines.files') !!}
</x-global::layout.page-header>

<div class="maincontent">


    <div id="fileManager">
        <x-global::layout.content-box>
            {!! $tpl->displayNotification() !!}
            <x-global::elements.section-header as="h5">{!! __('headline.browse_files_headline') !!}</x-global::elements.section-header>

        @if (can('files.upload'))
        <div class="uploadWrapper" data-lt-permitted>

            <x-global::forms.button tag="a" contentRole="default" id="cancelLink" link="javascript:void(0);" style="display:none;">{!! __('links.cancel') !!}</x-global::forms.button>
            <div class="extra" style="margin-top:5px;"></div>
            <div class="fileUploadDrop">
                <p><i>{!! __('text.drop_files') !!}</i></p>
                <div class="file-upload-input" style="margin:auto;  display:inline-block">
                    {{-- The uploader puts its own button here. This one keeps its place until then. --}}
                    <div class="uppy-FileInput-container"><span class="uppy-FileInput-btn tw-inline-block"> Browse</span></div>
                </div>
                <a href="javascript:void(0);" id="webcamClick">{!! __('label.webcam') !!}</a>
                <a href="javascript:void(0);" id="screencaptureLink">{!! __('label.screen_recording') !!}</a>
            </div>

            <!-- Progress bar #1 -->
            <div class="input-progress"></div>

            <div class="input-error"></div>

            <form id="upload-form"></form>

        </div>
        @endif
        </x-global::layout.content-box>
        <x-global::layout.content-box>

        <div class='mediamgr'>

            @if (count($files) === 0)
                <x-global::elements.empty-state icon="fa fa-file" :title="__('text.no_files')" id="noFilesYet" />
            @endif

            <div class="mediamgr_content">

                <ul id='medialist' class='listfile'>
                    @foreach ($files as $file)
                        <x-global::elements.card as="li" compact class="file-module-{{ $file['moduleId'] }}">
                            <x-global::actions.dropdown class="dropright" style="float:right;">
                                <li class="nav-header">{!! __('subtitles.file') !!}</li>
                                <li><a target="_blank" href="{{ BASE_URL }}/files/get?module={{ $file['module'] }}&encName={{ $file['encName'] }}&ext={{ $file['extension'] }}&realName={{ $file['realName'] }}">{!! __('links.download') !!}</a></li>

                                @if ($file['userId'] == session('userdata.id') || can('files.delete'))
                                    <li>
                                        <form method="post" action="{{ BASE_URL }}/files/browse{{ $openedAsPopup ? '?modalPopUp=true' : '' }}" id="deleteBrowsedFile-{{ $file['id'] }}" class="deleteFile" data-lt-permitted>@csrf</form>
                                        <a href="javascript:void(0);" class="delete" data-lt-permitted data-post-form="deleteBrowsedFile-{{ $file['id'] }}" data-post-field="delFile" data-post-value="{{ $file['id'] }}" data-post-confirm="{{ __('text.confirm_delete') }}"><i class="fa fa-trash"></i> {!! __('links.delete') !!}</a>
                                    </li>
                                @endif


                            </x-global::actions.dropdown>
                            <a class="imageLink" data-ext="{{ $file['extension'] }}" href="{{ BASE_URL }}/files/get?module={{ $file['module'] }}&encName={{ $file['encName'] }}&ext={{ $file['extension'] }}&realName={{ $file['realName'] }}">
                                @if (in_array(strtolower($file['extension']), $imgExtensions))
                                    <img style='max-height: 50px; max-width: 70px;' src="{{ BASE_URL }}/files/get?module={{ $file['module'] }}&encName={{ $file['encName'] }}&ext={{ $file['extension'] }}&realName={{ $file['realName'] }}" alt="" />
                                @else
                                    <img style='max-height: 50px; max-width: 70px;' src='{{ BASE_URL }}/dist/images/doc.png' />
                                @endif
                                <x-files::fileName :file="$file" />
                            </a>
                        </x-global::elements.card>
                    @endforeach

                <br class="clearall" />
                </ul>

                <br class="clearall" />

            </div><!--mediamgr_content-->

            <br class="clearall" />
        </div><!--mediamgr-->
        </x-global::layout.content-box>

    </div>
</div>

@once
@push('scripts')
<script type='text/javascript'>
    jQuery(document).ready(function(){

        jQuery('#widgetAction').click(function(){
            jQuery('.widgetList').toggle();
        });
        jQuery('#widgetAction2').click(function(){
            jQuery('.widgetList2').toggle();
        });
    });
</script>

<script type="text/javascript">
    jQuery(document).ready(function(){

        //Replaces data-rel attribute to rel.
        //We use data-rel because of w3c validation issue
        jQuery('a[data-rel]').each(function() {
            jQuery(this).attr('rel', jQuery(this).data('rel'));
        });

        //jQuery("#medialist a").colorbox();

        @if ($openedAsPopup)

            jQuery('#medialist a.imageLink').on("click", function(event){

                event.preventDefault();
                event.stopImmediatePropagation();

                var url = jQuery(this).attr("href");

                //File picker upload callback from editor
                window.filePickerCallback(url, {text: "file"});

                jQuery.nmTop().close();
            });

            jQuery(".deleteFile").nyroModal();

        @endif

        // Media Filter
        jQuery('#mediafilter a').on("click", function(){

            var filter = (jQuery(this).attr('href') != 'all')? '.'+jQuery(this).attr('href') : '*';
            jQuery('#medialist').isotope({ filter: filter });

            jQuery('#mediafilter li').removeClass('current');
            jQuery(this).parent().addClass('current');

            return false;
        });




    });
</script>


<script>
    // Same rule as FileManager::displayName(): append the extension only when the name lacks it.
    function uploadedFileDisplayName(file) {
        var name = String(file.realName || '');
        var ext = String(file.extension || '');
        return (ext === '' || name.toLowerCase().endsWith('.' + ext.toLowerCase())) ? name : name + '.' + ext;
    }


    // No upload controls without files.upload, so no uploader either.
    if ({{ can('files.upload') ? 'true' : 'false' }} && typeof uppy === 'undefined') {


    const uppy = new Uppy.Uppy({
            debug: false,
            autoProceed: true,
            restrictions: {
                maxFileSize: {{ $maxSize }}
            }
    });

    uppy.use(Uppy.DropTarget, { target: '#fileManager' });

    document.querySelector('.file-upload-input').replaceChildren();
    uppy.use(Uppy.FileInput, {
            target: '.file-upload-input',
        pretty: true,
        locale: {
                strings: {
                    chooseFiles: ' Browse',
                }
        }
    });
    uppy.use(Uppy.XHRUpload, {
        endpoint: '{{ BASE_URL }}/api/files?module=project&moduleId={{ $moduleId }}',
        formData: true,
        fieldName: 'file',
    });

    uppy.use(Uppy.StatusBar, {
        target: '.input-progress',
        hideUploadButton: true,
        hideAfterFinish: false,
    });

    uppy.use(Uppy.Form, { target: '#upload-form' });
    uppy.use(Uppy.Compressor);

    // Upload
    uppy.on("restriction-failed", (file, error) => {

        jQuery(".input-error").html("<span class='label-important'>"+error+"</span>");
        return false
    });

    uppy.on('upload-success', (file, response) => {

        jQuery(".input-error").text('');

        response = response.body;

        if(response.hasOwnProperty("moduleId")){

            // Same structure as the server-rendered tiles (elements.card as li, compact body).
            let html = '<li class="lt-card file-module-'+response.moduleId+'">' +
                        '<div class="lt-card-bd lt-card-bd--compact">' +
                            '<div class="inlineDropDownContainer dropright" style="float:right;">' +
                                '<a href="javascript:void(0);" class="dropdown-toggle ticketDropDown" data-toggle="dropdown">' +
                                    '<i class="fa fa-ellipsis-v" aria-hidden="true"></i>' +
                                '</a>' +
                                '<ul class="dropdown-menu">' +
                                    '<li class="nav-header">{!! __("subtitles.file") !!}</li>' +
                                    '<li><a target="_blank" href="{{ BASE_URL }}/files/get?module='+ response.module +'&encName='+ response.encName +'&ext='+ response.extension +'&realName='+ response.realName +'">{!! str_replace("'", '"', __("links.download")) !!}</a></li>'+
                                    {{-- The uploader may always delete the file they just added (Files::deleteFile). --}}
                                    '<li><form method="post" action="{{ BASE_URL }}/files/browse{{ $openedAsPopup ? '?modalPopUp=true' : '' }}" id="deleteBrowsedFile-'+ response.fileId +'" class="deleteFile" data-lt-permitted><input type="hidden" name="_token" value="'+ jQuery('meta[name=csrf-token]').attr('content') +'" /></form><a href="javascript:void(0);" class="delete" data-lt-permitted data-post-form="deleteBrowsedFile-'+ response.fileId +'" data-post-field="delFile" data-post-value="'+ response.fileId +'" data-post-confirm="{{ __("text.confirm_delete") }}"><i class="fa fa-trash"></i> {!! str_replace("'", '"', __("links.delete")) !!}</a></li>'+
                                '</ul>'+
                            '</div>'+
                            '<a class="imageLink" data-ext="'+ response.extension +'" href="{{ BASE_URL }}/files/get?module='+ response.module +'&encName='+ response.encName +'&ext='+ response.extension +'&realName='+ response.realName +'">'+
                                '<img style="max-height: 50px; max-width: 70px;" src="{{ BASE_URL }}/files/get?module='+ response.module +'&encName='+ response.encName +'&ext='+ response.extension +'&realName='+ response.realName +'" alt="" />'+

                                '<span class="filename" title="'+uploadedFileDisplayName(response)+'">'+uploadedFileDisplayName(response)+'</span>'+
                            '</a>'+
                        '</div>'+
                        '</li>';

                 jQuery("#noFilesYet").remove();
                 jQuery("#medialist").append(html);
        }

    });

    jQuery("#webcamClick").click(function(){
        jQuery(".uploadWrapper .extra").css("display", "flex");
        uppy.use(Uppy.Webcam, { target: '.extra' });
        jQuery("#cancelLink").show();
    });

    jQuery("#screencaptureLink").click(function(){
        jQuery(".uploadWrapper .extra").css("display", "flex");
        uppy.use(Uppy.ScreenCapture,
            {
                displayMediaConstraints: {
                    video: {
                        width: 1280,
                        height: 720,
                        frameRate: {
                            ideal: 3,
                            max: 5,
                        },
                        cursor: 'motion',
                        displaySurface: 'window',
                    },
                },
                target: '.extra'
            });
        jQuery("#cancelLink").show();
    });



    jQuery("#cancelLink").click(function(){
        const instance = uppy.getPlugin('Webcam');
        if(instance) {
            uppy.removePlugin(instance);
        }

        const instance2 = uppy.getPlugin('ScreenCapture');
        if(instance2) {
            uppy.removePlugin(instance2);
        }

        jQuery("#cancelLink").hide();

        jQuery(".uploadWrapper .extra").css("display", "none");


    });

    }

</script>
@endpush
@endonce

@endsection
