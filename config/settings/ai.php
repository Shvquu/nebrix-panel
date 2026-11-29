<?php

declare(strict_types=1);

/*
 * AI texts for staff (OpenAI API, "ChatGPT"). Off by default.
 * Shown in Admin → Settings → Marketing (group "ai").
 */
return [
    'ai.enabled' => ['group' => 'ai', 'type' => 'bool', 'default' => false, 'label' => 'Enable AI texts for staff', 'help' => 'Staff with the permission "Generate text drafts with AI" can have drafts written by the OpenAI API in the AI text studio and with the "Create with AI" buttons of the blog, landing page, newsletter, product, help article and canned response forms. The entered text is sent to OpenAI; nothing is saved or published automatically. OpenAI bills every request.'],
    'ai.api_key' => ['group' => 'ai', 'type' => 'string', 'default' => null, 'label' => 'OpenAI API key', 'secret' => true, 'help' => 'Create a project API key at platform.openai.com and set a spending limit for the project there. Stored encrypted, never shown again.', 'rules' => 'nullable|string|min:20|max:300|regex:/^[A-Za-z0-9_-]+$/'],
    'ai.organization' => ['group' => 'ai', 'type' => 'string', 'default' => '', 'label' => 'OpenAI organization ID (optional)', 'help' => 'Only needed when the key belongs to several organizations, e.g. org-…', 'rules' => 'nullable|string|max:64|regex:/^(org-[A-Za-z0-9]{4,60})?$/'],
    'ai.project' => ['group' => 'ai', 'type' => 'string', 'default' => '', 'label' => 'OpenAI project ID (optional)', 'help' => 'Bills the requests to this project, e.g. proj_…', 'rules' => 'nullable|string|max:64|regex:/^(proj_[A-Za-z0-9]{4,58})?$/'],
    'ai.model' => ['group' => 'ai', 'type' => 'string', 'default' => 'gpt-6.1-terra', 'label' => 'Model ID', 'help' => 'A model of the OpenAI models page that supports the Responses API and Structured Outputs.', 'rules' => 'required|string|max:64|regex:/^[a-z0-9._:-]{1,64}$/'],
    'ai.reasoning_effort' => ['group' => 'ai', 'type' => 'select', 'default' => 'low', 'label' => 'Reasoning effort', 'options' => ['default' => 'Model default (not sent)', 'none' => 'None', 'low' => 'Low (fast, inexpensive)', 'medium' => 'Medium', 'high' => 'High'], 'help' => 'Only for reasoning models. Choose "Model default" if the model rejects the setting.'],
    'ai.max_output_tokens' => ['group' => 'ai', 'type' => 'int', 'default' => 6000, 'label' => 'Maximum output tokens per text', 'help' => 'Includes the internal reasoning tokens of the model. A long blog post needs about 3,000.', 'rules' => 'required|int|min:256|max:32000'],
    'ai.daily_token_budget' => ['group' => 'ai', 'type' => 'int', 'default' => 200000, 'label' => 'Token budget per day for the whole installation', 'help' => 'Input and output tokens of all staff members together (day in the panel time zone). A request is only sent while the rest of the budget covers its maximum size.', 'rules' => 'required|int|min:1000|max:100000000'],
    'ai.user_hourly_limit' => ['group' => 'ai', 'type' => 'int', 'default' => 20, 'label' => 'Requests per staff member and hour', 'rules' => 'required|int|min:1|max:500'],
    'ai.default_language' => ['group' => 'ai', 'type' => 'select', 'default' => 'de', 'label' => 'Default language of the texts', 'options' => ['de' => 'Deutsch', 'en' => 'English']],
    'ai.default_tone' => ['group' => 'ai', 'type' => 'select', 'default' => 'professional', 'label' => 'Default tone', 'options' => ['professional' => 'Professional', 'friendly' => 'Friendly', 'factual' => 'Factual', 'enthusiastic' => 'Enthusiastic', 'relaxed' => 'Relaxed']],
    'ai.brand_facts' => ['group' => 'ai', 'type' => 'text', 'default' => '', 'label' => 'Company and brand facts for the AI (optional)', 'help' => 'E.g. what you offer, data center locations, support hours, values and preferred terms. Sent with every request together with the company name, the website address and the description of the start page – no personal data, no secrets.', 'rules' => 'nullable|string|max:3000'],
];
