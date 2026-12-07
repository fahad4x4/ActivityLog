<?php

$i18n = [

	'al_lang_Title'				=> 'Activity Log',
	'al_lang_Description'		=> 'Read-only audit trail of logins, logouts and admin activity.',

	'al_lang_tab_log'			=> 'Log',
	'al_lang_tab_settings'		=> 'Retention & Cleanup',
	'al_lang_readonly_note'		=> 'This log is read-only. Events are recorded automatically; the only management action available is deleting old records.',

	'al_lang_event'				=> 'Event',
	'al_lang_all_events'		=> 'All events',
	'al_lang_user'				=> 'User',
	'al_lang_from'				=> 'From',
	'al_lang_to'				=> 'To',
	'al_lang_filter'			=> 'Filter',
	'al_lang_reset'				=> 'Reset',
	'al_lang_time'				=> 'Time',
	'al_lang_ip'				=> 'IP address',
	'al_lang_details'			=> 'Details',
	'al_lang_source'			=> 'Source',
	'al_lang_core'				=> 'Core',
	'al_lang_plugin'			=> 'Plugin',
	'al_lang_pager'				=> 'Page %1$d of %2$d (%3$d records)',
	'al_lang_prev'				=> 'Previous',
	'al_lang_next'				=> 'Next',
	'al_lang_no_records'		=> 'No records match the current filters.',

	'al_lang_stat_total'		=> 'Records stored',
	'al_lang_stat_oldest'		=> 'Oldest record',
	'al_lang_stat_size'			=> 'File size',
	'al_lang_stat_core_failed'	=> 'Failed logins (core)',

	'al_lang_retention'			=> 'Retention period',
	'al_lang_retention_hint'	=> 'Records older than the selected period are removed automatically (checked at most once a day) and when you save. Choosing "Forever" disables automatic cleanup.',
	'al_lang_size_note'		=> 'Rotation is based on file size: the active log rotates at 5 MB and the 5 previous generations are kept. This is a size limit, not a time limit.',
	'al_lang_keep_for'			=> 'Keep records for',
	'al_lang_forever'			=> 'Forever',
	'al_lang_days'				=> 'days',
	'al_lang_save'				=> 'Save',

	'al_lang_delete_older'		=> 'Delete old records',
	'al_lang_delete_older_hint'	=> 'Delete this plugin\'s records older than the given number of days. The core failed-login log is not affected.',
	'al_lang_older_than'		=> 'Older than (days)',
	'al_lang_delete_now'		=> 'Delete now',

	'al_lang_delete_all'		=> 'Delete all records',
	'al_lang_delete_all_hint'	=> 'Delete every record stored by this plugin. This cannot be undone. The core failed-login log is managed from the Support page.',
	'al_lang_confirm_delete'	=> 'Are you sure? This action cannot be undone.',

	'al_lang_msg_settings_saved'	=> 'Retention period saved and applied.',
	'al_lang_msg_pruned'			=> 'Deleted %d record(s).',
	'al_lang_msg_cleared'			=> 'Deleted %d record(s).',
	'al_lang_msg_csrf'				=> 'Security token expired. Please try again.',

	'al_lang_original'			=> 'Original name',
	'al_lang_failed'				=> 'Failed',
	'al_lang_kind_create'		=> 'created',
	'al_lang_kind_update'		=> 'updated',

	'al_lang_ev_login_success'	=> 'Login',
	'al_lang_ev_login_failed'	=> 'Failed login',
	'al_lang_ev_logout'			=> 'Logout',
	'al_lang_ev_page_save'		=> 'Page saved',
	'al_lang_ev_page_delete'	=> 'Page deleted',
	'al_lang_ev_file_upload'	=> 'File uploaded',
	'al_lang_ev_backup_request'	=> 'Backup requested',

];
