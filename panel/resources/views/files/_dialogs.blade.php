{{-- File Manager dialogs. data-dialog-open fills their fields (data-dialog-values) or copies the
     current selection into them (data-dialog-selection). --}}
@php $hidden = fn () => '<input type="hidden" name="area" value="'.e($area).'"><input type="hidden" name="dir" value="'.e($path).'">'; @endphp

<dialog class="modal" id="dlg-folder" aria-labelledby="dlg-folder-title">
    <form method="POST" action="{{ route('files.mkdir', $application) }}">
        @csrf {!! $hidden() !!}
        <div class="modal-body">
            <h3 id="dlg-folder-title">New folder</h3>
            <div class="field mt-4">
                <label class="label" for="dlg-folder-name">Name</label>
                <input class="input" id="dlg-folder-name" name="name" required maxlength="255" autocomplete="off" placeholder="images">
                <span class="help">Created in /{{ $path }}</span>
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Create folder</button>
        </div>
    </form>
</dialog>

<dialog class="modal" id="dlg-file" aria-labelledby="dlg-file-title">
    <form method="POST" action="{{ route('files.create', $application) }}">
        @csrf {!! $hidden() !!}
        <div class="modal-body">
            <h3 id="dlg-file-title">New file</h3>
            <div class="field mt-4">
                <label class="label" for="dlg-file-name">Name</label>
                <input class="input" id="dlg-file-name" name="name" required maxlength="255" autocomplete="off" placeholder="about.html">
                <span class="help">An empty file, opened in the editor right after.</span>
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Create file</button>
        </div>
    </form>
</dialog>

<dialog class="modal" id="dlg-rename" aria-labelledby="dlg-rename-title">
    <form method="POST" action="{{ route('files.rename', $application) }}">
        @csrf {!! $hidden() !!}
        <input type="hidden" name="path">
        <div class="modal-body">
            <h3 id="dlg-rename-title">Rename</h3>
            <div class="field mt-4">
                <label class="label" for="dlg-rename-name">New name</label>
                <input class="input" id="dlg-rename-name" name="name" required maxlength="255" autocomplete="off">
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Rename</button>
        </div>
    </form>
</dialog>

@foreach (['move' => ['Move to another folder', 'Move', route('files.move', $application)], 'copy' => ['Copy to a folder', 'Copy', route('files.job', ['application' => $application, 'operation' => 'copy'])]] as $kind => [$title, $verb, $action])
    <dialog class="modal" id="dlg-{{ $kind }}" aria-labelledby="dlg-{{ $kind }}-title">
        <form method="POST" action="{{ $action }}">
            @csrf {!! $hidden() !!}
            <div data-dialog-paths></div>
            <div class="modal-body">
                <h3 id="dlg-{{ $kind }}-title">{{ $title }}</h3>
                <p class="mt-1 text-[13px] soft" data-dialog-summary></p>
                <div class="field mt-4">
                    <label class="label" for="dlg-{{ $kind }}-to">Destination folder</label>
                    <input class="input mono" id="dlg-{{ $kind }}-to" name="to" value="{{ $path }}" maxlength="4096" autocomplete="off" placeholder="(top of {{ \App\Files\Areas::ALL[$area][0] }})">
                    <span class="help">A path from the top of {{ \App\Files\Areas::ALL[$area][0] }}, for example <span class="mono">public/images</span>. Leave empty for the top. The folder must exist.</span>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
                <button type="submit" class="btn btn-primary">{{ $verb }}</button>
            </div>
        </form>
    </dialog>
@endforeach

<dialog class="modal" id="dlg-archive" aria-labelledby="dlg-archive-title">
    <form method="POST" action="{{ route('files.job', ['application' => $application, 'operation' => 'archive']) }}">
        @csrf {!! $hidden() !!}
        <div data-dialog-paths></div>
        <div class="modal-body">
            <h3 id="dlg-archive-title">Compress into a ZIP</h3>
            <p class="mt-1 text-[13px] soft" data-dialog-summary></p>
            <div class="field mt-4">
                <label class="label" for="dlg-archive-name">Archive name</label>
                <input class="input" id="dlg-archive-name" name="name" value="archive-{{ now()->format('Ymd-His') }}.zip" required maxlength="255" autocomplete="off">
                <span class="help">Created in /{{ $path }}. Protected files are left out.</span>
            </div>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Compress</button>
        </div>
    </form>
</dialog>

<dialog class="modal" id="dlg-extract" aria-labelledby="dlg-extract-title">
    <form method="POST" action="{{ route('files.job', ['application' => $application, 'operation' => 'extract']) }}">
        @csrf {!! $hidden() !!}
        <input type="hidden" name="path">
        <div class="modal-body">
            <h3 id="dlg-extract-title">Extract the archive</h3>
            <p class="mt-1 text-[13px] soft">Every entry is checked first. Links, unsafe paths and protected files (such as .env) are never extracted.</p>
            <div class="field mt-4">
                <label class="label" for="dlg-extract-to">Into the folder</label>
                <input class="input" id="dlg-extract-to" name="to" maxlength="255" autocomplete="off">
                <span class="help">A new folder in /{{ $path }}. Leave empty to extract right here.</span>
            </div>
            <label class="check mt-4"><input type="checkbox" name="strip_root" value="1" checked> <span>If everything is inside one folder, extract its content directly</span></label>
            <label class="check mt-2"><input type="checkbox" name="overwrite" value="1"> <span>Replace files that already exist</span></label>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-secondary" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Extract</button>
        </div>
    </form>
</dialog>
