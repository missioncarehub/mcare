@extends('trainer.layouts.app', ['title' => 'Review Quiz Submission | MCARE Trainer'])

@section('content')
    @include('trainer.quizzes.partials.attempt-review-content', ['isAdminView' => false])
@endsection
