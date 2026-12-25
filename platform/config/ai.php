<?php
return [
 'provider' => env('AI_PROVIDER','fake'),
 'gemini' => ['key'=>env('GEMINI_API_KEY'),'model'=>env('GEMINI_MODEL','gemini-2.0-flash')],
];
