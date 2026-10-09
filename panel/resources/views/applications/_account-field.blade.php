{{-- The hosting account a new website goes to, when the user may create in more than one.
     $accounts: the accounts where they may (User::creatableAccounts()). --}}
@if ($accounts->count() > 1)
    <div class="field">
        <label class="label" for="account">Hosting account</label>
        <select @class(['select', 'input-error' => $errors->has('account')]) id="account" name="account">
            @foreach ($accounts as $a)
                <option value="{{ $a->id }}" @selected((string) old('account', $accounts->sortBy('id')->first()?->id) === (string) $a->id)>{{ $a->name }}</option>
            @endforeach
        </select>
        <span class="help">Who the website belongs to: only this account's members see and manage it.</span>
    </div>
@endif
