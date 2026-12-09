<?php

namespace App\Enum;

enum TokenPurpose : string{
     case PURPOSE_EMAIL_VERIFICATION = 'PURPOSE_EMAIL_VERIFICATION';
     case PURPOSE_PASSWORD_RESET = 'PURPOSE_PASSWORD_RESET';



}