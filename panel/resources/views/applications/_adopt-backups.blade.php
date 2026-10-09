@can('admin')
    @if (session('offer_adopt') || old('adopt_backups'))
        <label class="check"><input type="checkbox" name="adopt_backups" value="1" @checked(old('adopt_backups'))> <span>Reuse the kept backups of the earlier website with this identifier: they become this website's. Only if it is the same website; otherwise choose another identifier, or delete them in Settings → Kept backups.</span></label>
    @endif
@endcan
