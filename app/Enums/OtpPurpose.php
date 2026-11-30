<?php

namespace App\Enums;

enum OtpPurpose: string
{
    case Signup = 'signup';
    case PasswordReset = 'password_reset';
    /** A parent opening their child's attendance on the family link (App\Support\ParentAccess). */
    case ParentAccess = 'parent_access';
}
