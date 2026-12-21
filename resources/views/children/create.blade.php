@extends('layouts.app')
@section('title', 'Add Child')
@section('content')
{{-- Add, as tabs in one card (Jordan's brief, 6 Nov 2026): six tabs under a
     summary strip, Back / Next / Add child along the bottom. Capped at 1120px,
     the width the brief draws it at. The PDF review keeps the stacked shape. --}}
<div class="ca-page">
    <div class="ca-header">
        <div class="min-w-0">
            <p class="ca-eyebrow">Children · New record</p>
            <h1 class="ca-title">Add child</h1>
            <p class="ca-subtitle">Create a child record for your daycare roster. First and last name are enough to save as Pending; to save as Active, also add a date of birth, a parent or guardian and an emergency contact.</p>
        </div>
        <a href="{{ route('children.document-import.create') }}" class="ca-btn">Import PDF / image</a>
    </div>
    {{-- Offered when this device holds an unsaved Add child draft: see children.partials.draft-script. --}}
    <div class="ca-draft" data-draft-offer hidden role="status" style="display: none; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; padding: 12px 16px; border-radius: 12px; border: 1px solid #bcd0f5; background: #eef4ff; color: #1e3a8a; font-size: 14px;">
        <span style="font-weight: 600;" data-draft-text>Restore your unsaved draft?</span>
        <span style="display: flex; gap: 8px; margin-left: auto;">
            <button type="button" class="ca-btn" data-draft-discard>Discard</button>
            <button type="button" class="ca-btn ca-btn-primary" data-draft-restore>Restore</button>
        </span>
    </div>
    @include('children.form', ['action' => route('children.store'), 'method' => 'POST', 'child' => null, 'submit' => 'Add child', 'nextLan' => $nextLan, 'tabbed' => true, 'draft' => true])
</div>
@endsection
