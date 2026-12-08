<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'AI Quiz Generator';
$string['aiquizgen:view'] = 'View AI Quiz Generator';
$string['aiquizgen:generate'] = 'Generate quizzes using AI';
$string['aiquizgen:manage'] = 'Manage AI Quiz Generator settings';
$string['settings_general'] = 'General Configuration';
$string['settings_general_desc'] = 'Configure global settings for AI-powered quiz generation.';
$string['enablecoursetab'] = 'Enable Course Navigation Tab';
$string['enablecoursetab_desc'] = 'When enabled, adds an "AI Quiz Generator" tab to the secondary navigation of courses.';
$string['maxquestions'] = 'Maximum Questions per Request';
$string['maxquestions_desc'] = 'The maximum number of questions a teacher can generate in a single session.';
$string['settings_avalai'] = 'AvalAI Service (Direct Access)';
$string['settings_avalai_desc'] = 'Connect directly to AvalAI for ultra-fast generation via DeepSeek V4 Flash, Gemini Flash, or OpenAI models.';
$string['engine_avalai'] = 'AvalAI Direct Service (Recommended: DeepSeek V4.1 Flash)';
$string['avalai_api_key'] = 'AvalAI API Key';
$string['avalai_api_key_desc'] = 'Valid API key from avalai.ir or avalai.org.';
$string['avalai_model'] = 'AvalAI Model ID';
$string['avalai_model_desc'] = 'Exact model ID on AvalAI (e.g. deepseek-v4.1-flash).';
$string['avalai_endpoint'] = 'AvalAI API Endpoint';
$string['avalai_endpoint_desc'] = 'Base URL for API requests (default: https://api.avalai.org/v1).';
$string['avalai_api_error'] = 'AvalAI API communication failed: {$a}';
$string['settings_mastra'] = 'Mastra AI Workflow Orchestrator';
$string['settings_mastra_desc'] = 'Configuration for connecting to the Mastra TypeScript Agentic Workflow engine for durable, multi-step generation with Human-in-the-Loop.';
$string['ai_engine'] = 'AI Execution Engine';
$string['ai_engine_desc'] = 'Select the provider route approved for standalone quiz generation. Sites with Rayesh Core use its configured processing service.';
$string['engine_disabled'] = 'Disabled';
$string['engine_mastra_hybrid'] = 'Mastra Agent Workflow';
$string['mastra_api_key'] = 'Mastra API key';
$string['mastra_api_key_desc'] = 'Bearer credential for the approved HTTPS workflow endpoint.';
$string['mastra_http_error'] = 'Mastra workflow request failed. {$a}';
$string['ai_route_unconfigured'] = 'The selected AI provider route is disabled or incompletely configured. Contact the site administrator.';
$string['ai_request_invalid'] = 'The AI request could not be encoded or exceeds the allowed size.';
$string['ai_moodle_disabled'] = 'The Moodle AI route is disabled for quiz generation. Ask the site administrator to select an approved direct provider route.';
$string['mastra_endpoint'] = 'Mastra Workflow Endpoint URL';
$string['mastra_endpoint_desc'] = 'Enter the approved HTTPS URL of the Mastra quiz workflow and configure its bearer credential.';
$string['mastra_reprompt_unsupported'] = 'The Mastra workflow supports generating a new quiz. Editing individual questions with AI requires another approved route.';
$string['default_category_name'] = 'AI Generated Questions';
$string['default_quiz_intro'] = 'This quiz was generated with AI assistance and approved by the course instructor.';
$string['publish_success_message'] = 'The questions were successfully added to the Question Bank and the Quiz activity is live in your course.';
$string['legacystudiorequired'] = 'Use Rayesh Studio to select sources, generate, review and publish quizzes on this site.';
$string['privacy:busy'] = 'Rayesh quiz data is in use. Try again.';
$string['privacy:sessionerased'] = 'This quiz generation session was erased.';
$string['privacy:metadata:actor'] = 'The user who requested the quiz generation or publication.';
$string['privacy:metadata:configuration'] = 'The settings or edit information for a generation session.';
$string['privacy:metadata:prompt'] = 'The session instructions or reprompt supplied by the teacher.';
$string['privacy:metadata:provider'] = 'The approved provider selected for standalone quiz generation.';
$string['privacy:metadata:providercontext'] = 'Course and, for workflow requests, teacher identifiers attached to standalone generation.';
$string['privacy:metadata:question'] = 'The generated question and its authoring data.';
$string['privacy:metadata:questionid'] = 'The linked native Moodle question.';
$string['privacy:metadata:questions'] = 'Question data retained with standalone generation sessions.';
$string['privacy:metadata:quiz'] = 'The linked native Moodle quiz.';
$string['privacy:metadata:sessionid'] = 'The generation session containing the question.';
$string['privacy:metadata:sessions'] = 'Standalone quiz generation and publication sessions.';
$string['privacy:metadata:sources'] = 'Text extracted from the teacher’s selected course files.';
$string['privacy:metadata:status'] = 'The state of the generation session.';
$string['privacy:metadata:time'] = 'The time the generation session was created or updated.';
$string['json_parse_error'] = 'Could not parse the AI response as structured JSON. Please retry. {$a}';
$string['ai_quiz_response_truncated'] = 'The AI reached its output limit before finishing the quiz. Request fewer questions and try again. {$a}';
$string['invalid_questions_payload'] = 'Invalid questions payload provided.';
$string['source_unavailable'] = 'A selected course file is unavailable. Refresh the source list and select the files again.';
$string['source_required'] = 'Select at least one course file to generate quiz questions.';
$string['source_extraction_failed'] = 'No readable text was extracted from “{$a}”. Replace or remove this file and try again.';
$string['source_pdf_preparation_required'] = '“{$a}” needs text recognition. In Rayesh Studio, select this PDF and choose Extract and review text. After extraction finishes, choose Create a quiz from this source.';
$string['prepare_pdf_in_studio'] = 'Prepare a scanned PDF in Rayesh Studio';
$string['quizpublicationheading'] = 'Publish Moodle quiz';
$string['quizpublicationsummary'] = '{$a->title} · Revision {$a->revision} · {$a->purpose}';
$string['quizpublication_practice'] = 'Practice';
$string['quizpublication_graded'] = 'Graded';
$string['quizpublicationactivate'] = 'Publish approved quiz';
$string['quizpublicationinvalid'] = 'The quiz release could not be verified. Check the approval and native quiz settings.';
$string['quizpublicationunsupportedtype'] = 'A selected question type cannot be published on this Moodle installation.';
$string['quizpublicationinvalidmark'] = 'Enter a positive question mark with up to five decimal places before publishing.';
$string['quizpublicationbusy'] = 'This Quiz is being published. Try again.';
