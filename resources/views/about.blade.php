@extends('layouts.app')

@section('title', __('app.nav_about'))

@section('content')

    <div class="about-header">
        <h2>{{ __('app.nav_about') }}</h2>
        <p class="about-system-name">{{ __('app.app_name') }}</p>
    </div>

    <div class="about-description-card">
        <p>{{ __('app.about_description_p1') }}</p>
        <p>{{ __('app.about_description_p2') }}</p>

        <p>{{ __('app.about_description_p3_intro') }}</p>
        <ul class="about-inline-list">
            <li>{{ __('app.about_description_field_1') }}</li>
            <li>{{ __('app.about_description_field_2') }}</li>
            <li>{{ __('app.about_description_field_3') }}</li>
            <li>{{ __('app.about_description_field_4') }}</li>
            <li>{{ __('app.about_description_field_5') }}</li>
            <li>{{ __('app.about_description_field_6') }}</li>
            <li>{{ __('app.about_description_field_7') }}</li>
        </ul>

        <p>{{ __('app.about_description_linking_intro') }}</p>
        <ul class="about-inline-list">
            <li>{{ __('app.about_description_link_1') }}</li>
            <li>{{ __('app.about_description_link_2') }}</li>
            <li>{{ __('app.about_description_link_3') }}</li>
        </ul>

        <p>{{ __('app.about_description_linking_outro') }}</p>
    </div>

    <div class="about-participants-card">
        <h3 class="about-section-title">{{ __('app.about_participants_label') }}</h3>
        <ol class="about-participants-list">
            <li>{{ __('app.about_participant_1') }}</li>
            <li>{{ __('app.about_participant_2') }}</li>
            <li>{{ __('app.about_participant_3') }}</li>
            <li>{{ __('app.about_participant_4') }}</li>
            <li>{{ __('app.about_participant_5') }}</li>
            <li>{{ __('app.about_participant_6') }}</li>
            <li>{{ __('app.about_participant_7') }}</li>
            <li>{{ __('app.about_participant_8') }}</li>
            <li>{{ __('app.about_participant_9') }}</li>
            <li>{{ __('app.about_participant_10') }}</li>
        </ol>
    </div>

    <div class="about-supervisors-card">
        <h3 class="about-section-title">{{ __('app.about_supervisors_label') }}</h3>
        <ul class="about-supervisors-list">
            <li>{{ __('app.about_supervisor_1') }}</li>
            <li>{{ __('app.about_supervisor_2') }}</li>
        </ul>
    </div>

@endsection
