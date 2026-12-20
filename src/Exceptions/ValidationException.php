<?php

namespace Nightround\Monitoring\Exceptions;

class ValidationException extends ApiException
{
    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        $errors = $this->body['errors'] ?? [];

        return is_array($errors) ? $errors : [];
    }
}
