<?php
declare(strict_types=1);

/**
 * Ready-made sets a new project starts from (C1-BUILDPLAN.md section 6):
 * level names (Q12 B, LMS L5a-2 A) and status labels (P-1, P-1a A).
 *
 * Data, not code: Presets reads it; migration 0006 uses it for existing
 * projects. Modules and bundles add their own sets in M1 (LMS L1a). Keys
 * are never shown; names and labels are, and pass through the
 * terminology rule.
 *
 * (Named preset-sets.php, not presets.php: Windows does not tell file names
 * apart by case, so presets.php and the class file Presets.php are one
 * file there.)
 *
 * levels:   key => [name, [[singular, plural], ...]]  1 to 4 levels; the
 *           unused levels are always the deepest
 * statuses: key => [name, [[label, tone], ...]]       tone: good, watch,
 *           problem, paused
 * tags:     key => [name, [[tag name, color], ...]]   C5 P-2 A; color one
 *           of Presets::COLORS or null; the form adds "None" (and, for a
 *           sub-project, "Same as <parent>") itself
 */
return [
	'levels' => [
		'project' => ['Project', [
			['Milestone', 'Milestones'],
			['Task list', 'Task lists'],
			['Task', 'Tasks'],
			['Sub-task', 'Sub-tasks'],
			]],
		'course' => ['Course', [
			['Unit', 'Units'],
			['Lesson', 'Lessons'],
			['Assignment', 'Assignments'],
			]],
		],

	'statuses' => [
		'general' => ['General', [
			['On track', 'good'],
			['At risk', 'watch'],
			['On hold', 'paused'],
			]],
		'school' => ['School', [
			['On schedule', 'good'],
			['Behind', 'watch'],
			['Paused', 'paused'],
			]],
		'client' => ['Client work', [
			['In progress', 'good'],
			['Waiting on client', 'watch'],
			['Blocked', 'problem'],
			['On hold', 'paused'],
			]],
		],

	'tags' => [
		'work' => ['Work', [
			['Urgent', 'red'],
			['Waiting', 'amber'],
			['Blocked', 'orange'],
			['Idea', 'purple'],
			['Done for week', 'green'],
			]],
		'school' => ['School', [
			['Ready', 'blue'],
			['Needs redo', 'orange'],
			['Graded', 'green'],
			['Extra credit', 'purple'],
			['Review', 'amber'],
			]],
		],
	];
