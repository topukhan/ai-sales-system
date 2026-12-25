<?php
return [
 'provider' => env('AI_PROVIDER','fake'),
 // Platform fallback key; a merchant BYOK key in DB overrides it.
 'gemini' => ['key'=>env('GEMINI_API_KEY'),'model'=>env('GEMINI_MODEL','gemini-2.0-flash')],
];
