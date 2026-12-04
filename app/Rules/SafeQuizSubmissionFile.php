<?php

namespace App\Rules;

use App\Support\QuizSubmissionFileSecurity;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class SafeQuizSubmissionFile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            $fail('Upload a valid PDF or image file.');

            return;
        }

        if ($message = QuizSubmissionFileSecurity::validationError($value)) {
            $fail($message);
        }
    }
}
