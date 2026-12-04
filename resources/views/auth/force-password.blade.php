<x-guest-layout>

    <h2 class="text-xl font-bold text-gray-800 mb-1">Choose your own password</h2>

    <p class="text-sm text-gray-600 mb-4">
        The password you were given was made up for you and sent to you, so it is
        not private. Before you carry on, please choose one of your own.
    </p>

    <form method="POST" action="{{ route('password.force.update') }}">
        @csrf

        <div>
            <x-input-label for="current_password" value="The password you were given" />
            <x-text-input id="current_password" name="current_password" type="password"
                          class="mt-1 block w-full" autocomplete="current-password" required autofocus />
            <x-input-error :messages="$errors->get('current_password')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password" value="New password" />
            <x-text-input id="password" name="password" type="password"
                          class="mt-1 block w-full" autocomplete="new-password" required />
            <p class="text-xs text-gray-500 mt-1">At least 8 characters, with letters and numbers.</p>
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password_confirmation" value="New password again" />
            <x-text-input id="password_confirmation" name="password_confirmation" type="password"
                          class="mt-1 block w-full" autocomplete="new-password" required />
        </div>

        <div class="flex items-center justify-between mt-6">
            <x-primary-button>Save and continue</x-primary-button>
        </div>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-4 text-center">
        @csrf
        <button class="text-sm text-gray-500 underline">Log out instead</button>
    </form>

</x-guest-layout>
