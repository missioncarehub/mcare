@extends('admin.layouts.app', ['title' => 'Review Quiz Submission | MCARE Admin'])

@section('content')
    @include('trainer.quizzes.partials.attempt-review-content', ['isAdminView' => true])
@endsection
