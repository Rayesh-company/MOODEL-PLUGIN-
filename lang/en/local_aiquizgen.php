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
$string['ai_engine_desc'] = 'Choose AI engine: Mastra Hybrid (with automatic Moodle AI fallback), or native Moodle core_ai only.';
$string['engine_mastra_hybrid'] = 'Mastra Agent Workflow (with automatic Moodle AI fallback)';
$string['engine_moodle_ai'] = 'Moodle native core_ai only';
$string['mastra_endpoint'] = 'Mastra Workflow Endpoint URL';
$string['mastra_endpoint_desc'] = 'Full URL to the Mastra quiz workflow (e.g. http://localhost:3000/api/workflows/quiz-generation-workflow)';
$string['default_category_name'] = 'AI Generated Questions';
$string['default_quiz_intro'] = 'This quiz was generated with AI assistance and approved by the course instructor.';
$string['publish_success_message'] = 'The questions were successfully added to the Question Bank and the Quiz activity is live in your course.';
$string['ai_generation_failed'] = 'AI generation request failed: {$a}';
$string['json_parse_error'] = 'Could not parse the AI response as structured JSON. Please retry.';
$string['invalid_questions_payload'] = 'Invalid questions payload provided.';

// Modules 03 and 15.
$string['learning_heading'] = 'Learning tools (modules 03 and 15)';
$string['enabletranscripts'] = 'Enable lecture transcription';
$string['enabletranscripts_desc'] = 'Allow course teachers to prepare and publish transcripts. Off by default.';
$string['enableassistant'] = 'Enable student assistant';
$string['enableassistant_desc'] = 'Allow course users to ask questions of approved or visible course sources. Off by default.';
$string['enablelocalrerank'] = 'Use the optional local model to select evidence';
$string['enablelocalrerank_desc'] = 'Requires the trusted local worker and a local Ollama model. Only verbatim retrieved excerpts are displayed.';
$string['lectureworker'] = 'Local lecture worker executable';
$string['lectureworker_desc'] = 'Absolute path to the administrator-installed executable. Run under the Moodle service account, outside the web root. No cloud API credentials.';
$string['aiquizgen:lecturemanage'] = 'Prepare, review and publish learning sources';
$string['aiquizgen:lectureview'] = 'Read published lecture transcripts';
$string['aiquizgen:assistantuse'] = 'Use the course student assistant';
$string['transcripts'] = 'Lecture transcripts';
$string['assistant'] = 'Student assistant';
$string['transcripts_intro'] = 'Prepare searchable lecture transcripts. Only teacher-approved transcripts of currently accessible files are visible to students.';
$string['assistant_intro'] = 'Ask a question of this course. Answers are source excerpts, not general knowledge; matching is limited and may not find every relevant passage. Questions are not saved by this module.';
$string['managesources'] = 'Teacher source management';
$string['choosesource'] = 'Choose source';
$string['transcriptlanguage'] = 'Lecture language';
$string['languageauto'] = 'Detect automatically';
$string['prepare'] = 'Prepare in background';
$string['nofiles'] = 'No supported accessible files found. Upload a File or Folder resource in this course first.';
$string['sourcequeued'] = 'Source queued. Moodle cron will prepare a draft.';
$string['sourceupdated'] = 'Source updated.';
$string['reviewtext'] = 'Review and correct the text before publication';
$string['save'] = 'Save unpublished draft';
$string['publish'] = 'Approve and publish';
$string['deletesource'] = 'Delete prepared source';
$string['status_queued'] = 'Queued / processing';
$string['status_draft'] = 'Unpublished draft';
$string['status_published'] = 'Published';
$string['status_failed'] = 'Preparation failed. Delete this item and retry after correcting the source or worker.';
$string['stalesource'] = 'Source removed, changed or no longer accessible';
$string['publishedsources'] = 'Available course sources';
$string['nosources'] = 'No accessible course sources are available yet.';
$string['allsources'] = 'All accessible sources';
$string['askquestion'] = 'Your question about the course';
$string['searchtranscripts'] = 'Search lecture text';
$string['ask'] = 'Find answer';
$string['search'] = 'Search';
$string['matchingexcerpts'] = 'Matching source excerpts';
$string['selectedevidence'] = 'Source excerpts selected by the local assistant';
$string['noevidence'] = 'No matching evidence was found in the accessible course sources. Try different wording or ask your instructor.';
$string['originalsource'] = 'Open original course resource';
$string['invalidsource'] = 'This source is unavailable, has changed, or is unsupported.';
$string['invalidbody'] = 'The text is empty or exceeds the supported size.';
$string['learningbusy'] = 'This source is being processed. Try again after the task finishes.';
$string['workernotconfigured'] = 'The local lecture worker is not configured or executable.';
$string['workerfailed'] = 'Local source processing failed or exceeded its limits.';
$string['moduledisabled'] = 'This learning module is not enabled for your access.';
