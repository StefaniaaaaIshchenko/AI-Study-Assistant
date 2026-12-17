<?php
return [
    "provider"   => "gemini",
    "gemini_key" => getenv("GEMINI_API_KEY") ?: "",
    "groq_key"   => getenv("GROQ_API_KEY") ?: "",
    "openai_key" => getenv("OPENAI_API_KEY") ?: "",
    "model"      => "gpt-4o-mini",
];
