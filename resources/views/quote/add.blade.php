@extends('layouts.public')

@section('title', 'Demander un devis')
@section('meta_description', "Demandez un devis gratuit et sans engagement pour votre évacuation sanitaire ou vos soins à l'étranger avec Relief Services.")

@section('content')
    <section class="bg-canvas">
        <div class="mx-auto max-w-3xl px-4 py-16 lg:px-6 lg:py-20">
            <span class="eyebrow">Demande de devis</span>
            <h1 class="mt-3 font-display text-3xl font-extrabold text-ink sm:text-4xl">Vous souhaitez vous soigner à l'étranger&nbsp;?</h1>
            <p class="mt-3 text-ink-muted">Renseignez les informations du patient, précisez votre demande et joignez le dossier médical. Notre équipe revient vers vous sous 72&nbsp;heures maximum.</p>

            @if (session('success'))
                <x-ui.alert type="success" class="mt-6">{{ session('success') }}</x-ui.alert>
            @endif
            @if (session('error'))
                <x-ui.alert type="danger" class="mt-6">{{ session('error') }}</x-ui.alert>
            @endif
            @if ($errors->any())
                <x-ui.alert type="danger" class="mt-6">
                    <ul class="list-inside list-disc space-y-1">
                        @foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach
                    </ul>
                </x-ui.alert>
            @endif

            @php
                $steps = [
                    ['id' => 'etape-patient', 'short' => 'Patient', 'title' => 'Informations patient', 'hint' => 'Identité de la personne à prendre en charge.'],
                    ['id' => 'etape-demande', 'short' => 'Demande', 'title' => 'Détails de la demande', 'hint' => 'Type de demandeur, destination et service sollicité.'],
                    ['id' => 'etape-pieces', 'short' => 'Pièces', 'title' => 'Pièces justificatives', 'hint' => "Formats acceptés : PDF, JPG ou PNG (10\u{00A0}Mo max par fichier)."],
                ];
            @endphp

            <nav aria-label="Étapes de la demande" class="mt-8">
                <ol class="flex flex-wrap items-center gap-x-2 text-[15px] font-semibold">
                    @foreach ($steps as $i => $step)
                        <li class="flex items-center gap-2">
                            @if ($i > 0)<span class="h-px w-5 bg-line-strong sm:w-8" aria-hidden="true"></span>@endif
                            <a href="#{{ $step['id'] }}" class="inline-flex min-h-[44px] items-center gap-2 text-ink transition-colors hover:text-primary-600">
                                <span class="flex h-6 w-6 items-center justify-center rounded-full border-[1.5px] border-primary-600 text-[13px] font-bold text-primary-600" aria-hidden="true">{{ $i + 1 }}</span>
                                {{ $step['short'] }}
                            </a>
                        </li>
                    @endforeach
                </ol>
            </nav>

            <form method="POST" action="{{ route('quote') }}" enctype="multipart/form-data" class="mt-4 space-y-6" data-submit-once>
                @csrf

                {{-- ============ Informations patient ============ --}}
                <x-ui.card padding="p-6 sm:p-8" id="{{ $steps[0]['id'] }}" class="scroll-mt-24">
                    @include('quote.partials.step-heading', ['number' => 1, 'step' => $steps[0]])

                    <div class="mt-6 grid gap-5 sm:grid-cols-2">
                        <div>
                            <label for="lastname" class="field-label">Nom <span class="text-accent-600">*</span></label>
                            <input type="text" id="lastname" name="lastname" value="{{ old('lastname') }}" placeholder="Nom" required
                                   class="field">
                            @error('lastname')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="firstname" class="field-label">Prénom</label>
                            <input type="text" id="firstname" name="firstname" value="{{ old('firstname') }}" placeholder="Prénom"
                                   class="field">
                            @error('firstname')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="birthday" class="field-label">Date de naissance <span class="text-accent-600">*</span></label>
                            <input type="date" id="birthday" name="birthday" value="{{ old('birthday') }}" required
                                   class="field">
                            @error('birthday')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="gender" class="field-label">Genre <span class="text-accent-600">*</span></label>
                            <select id="gender" name="gender" required
                                    class="field">
                                <option value="M" @selected(old('gender', 'M') === 'M')>Masculin</option>
                                <option value="F" @selected(old('gender') === 'F')>Féminin</option>
                            </select>
                            @error('gender')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="email" class="field-label">Email <span class="text-accent-600">*</span></label>
                            <input type="email" id="email" name="email" value="{{ old('email') }}" placeholder="nom.prenom@domaine.com" required
                                   class="field">
                            @error('email')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="phone" class="field-label">Téléphone <span class="text-accent-600">*</span></label>
                            <input type="tel" id="phone" name="phone" value="{{ old('phone') }}" placeholder="074010203" required
                                   class="field">
                            @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </x-ui.card>

                {{-- ============ Détails de la demande ============ --}}
                <x-ui.card padding="p-6 sm:p-8" id="{{ $steps[1]['id'] }}" class="scroll-mt-24">
                    @include('quote.partials.step-heading', ['number' => 2, 'step' => $steps[1]])

                    <div class="mt-6 grid gap-5 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label for="category" class="field-label">Catégorie <span class="text-accent-600">*</span></label>
                            <select id="category" name="category" required
                                    class="field">
                                <option @selected(!old('category'))>Choisir...</option>
                                <option @selected(old('category') === 'Particulier')>Particulier</option>
                                <option @selected(old('category') === 'Entreprise')>Entreprise</option>
                                <option @selected(old('category') === 'Assurance')>Assurance</option>
                                <option @selected(old('category') === 'Établissement Sanitaire')>Établissement Sanitaire</option>
                                <option @selected(old('category') === 'Autre')>Autre</option>
                            </select>
                            @error('category')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="country_id" class="field-label">Pays de destination <span class="text-accent-600">*</span></label>
                            <select id="country_id" name="country_id" required
                                    class="field">
                                @if ($country_check)
                                    <option value="{{ $country_check->id }}">{{ $country_check->label }}</option>
                                @endif
                                @foreach ($countries as $country)
                                    <option value="{{ $country->id }}" @selected(old('country_id') == $country->id)>{{ $country->label }}</option>
                                @endforeach
                            </select>
                            @error('country_id')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="service_id" class="field-label">Service sollicité <span class="text-accent-600">*</span></label>
                            <select id="service_id" name="service_id" required
                                    class="field">
                                @if ($service_check)
                                    <option value="{{ $service_check->id }}">{{ $service_check->label }}</option>
                                @endif
                                @foreach ($services as $service)
                                    <option value="{{ $service->id }}" @selected(old('service_id') == $service->id)>{{ $service->label }}</option>
                                @endforeach
                            </select>
                            @error('service_id')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </x-ui.card>

                {{-- ============ Pièces justificatives ============ --}}
                <x-ui.card padding="p-6 sm:p-8" id="{{ $steps[2]['id'] }}" class="scroll-mt-24">
                    @include('quote.partials.step-heading', ['number' => 3, 'step' => $steps[2]])

                    <div class="mt-6 space-y-5">
                        <div>
                            <label for="join_piece_passport" class="field-label">Copie de votre passeport <span class="text-accent-600">*</span></label>
                            <input type="file" id="join_piece_passport" name="join_piece_passport" required
                                   class="field field-file">
                            @error('join_piece_passport')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="join_piece_rapport" class="field-label">Rapport médical de votre médecin traitant <span class="text-accent-600">*</span></label>
                            <input type="file" id="join_piece_rapport" name="join_piece_rapport" required
                                   class="field field-file">
                            @error('join_piece_rapport')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="join_piece_examen" class="field-label">Examens effectués (IRM, scanner, radiographie, biopsies…) <span class="text-accent-600">*</span></label>
                            <input type="file" id="join_piece_examen" name="join_piece_examen" required
                                   class="field field-file">
                            @error('join_piece_examen')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <x-ui.alert type="info" class="mt-6">
                        <ul class="list-inside list-disc space-y-1">
                            <li>Assurez-vous que tous les documents demandés ont bien été téléversés.</li>
                            <li>La procédure prendra plus de temps si le dossier médical est incomplet.</li>
                            <li>Vous pouvez nous contacter sous 48&nbsp;h pour compléter le dossier.</li>
                            <li class="font-semibold">En cas de désistement, les frais de dossier ne sont pas remboursables.</li>
                        </ul>
                    </x-ui.alert>
                </x-ui.card>

                {{-- ============ Consentement + envoi ============ --}}
                <div>
                    <label for="gridCheck" class="flex items-start gap-3 text-base text-ink">
                        <input type="checkbox" id="gridCheck" required
                               class="mt-0.5 h-5 w-5 flex-none rounded border-[1.5px] border-line-strong text-primary-600 focus:ring-2 focus:ring-primary-600/15">
                        <span>J'accepte <a target="_blank" rel="noopener" href="{{ route('cgu') }}" class="font-semibold text-primary-600 underline-offset-2 hover:text-primary-700 hover:underline">les termes et conditions d'utilisation</a>.</span>
                    </label>

                    <div class="mt-6">
                        <x-ui.button type="submit" variant="accent" class="w-full disabled:cursor-wait disabled:opacity-70 sm:w-auto">Envoyer ma demande</x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </section>

    @push('scripts')
    <script>
        (function () {
            // Medical files can take a while to upload: block a second submit and say so.
            const form = document.querySelector('form[data-submit-once]');
            if (!form) return;
            const button = form.querySelector('button[type="submit"]');
            const label = button ? button.textContent : '';
            form.addEventListener('submit', function () {
                if (!button) return;
                button.disabled = true;
                button.textContent = 'Envoi en cours…';
            });
            window.addEventListener('pageshow', function (event) {
                if (event.persisted && button) {
                    button.disabled = false;
                    button.textContent = label;
                }
            });
        })();
    </script>
    @endpush
@endsection
