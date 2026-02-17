<?php
/* Copyright (C) 2025 Your Name <your@email.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file       class/actions_agendalimit.class.php
 * \ingroup    agendalimit
 * \brief      Hook actions for agenda limit module v2.0.0
 *
 * Enforcement strategy (by view):
 *
 *   Calendar views — index.php (month/week/day), context "agenda":
 *     1. printFieldListFrom  → SQL JOIN filter prevents DB events from loading
 *     2. eventOptions        → hides non-DB events (birthdays, holidays, iCal)
 *     3. doActions           → clamps navigation so user can't browse past limit
 *
 *   List view — list.php, context "agendalist":
 *     1. printFieldListWhere → SQL WHERE filter
 *     2. doActions           → clamps date-range inputs
 *
 *   Per-user view — peruser.php, context "agenda":
 *     1. formatEvent         → hides events during rendering
 *     2. doActions           → clamps navigation
 *
 *   Event card — card.php, context "actioncard":
 *     1. doActions           → accessforbidden() if event date > limit
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';

/**
 * Class ActionsAgendaLimit
 */
class ActionsAgendaLimit extends CommonHookActions
{
    /**
     * @var DoliDB Database handler
     */
    public $db;

    /**
     * @var string Error code or message
     */
    public $error = '';

    /**
     * @var array Errors
     */
    public $errors = array();

    /**
     * @var array Hook results
     */
    public $results = array();

    /**
     * @var string Return value for output hooks
     */
    public $resprints;

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Return the cached maxDate for the current user, or false if no limit.
     * Centralises the enabled/admin/bypass checks so every hook method
     * can call this without repeating boilerplate.
     *
     * @return int|null  Unix timestamp, or null when no restriction applies
     */
    private function getMaxDate()
    {
        global $conf, $user;

        if (empty($conf->global->AGENDALIMIT_ENABLED)) {
            return null;
        }
        if (!empty($user->admin)) {
            return null;
        }

        dol_include_once('/agendalimit/class/agendalimit.class.php');
        return AgendaLimit::getMaxDateForUser($user);
    }

    // ------------------------------------------------------------------
    //  doActions  — navigation clamping + card access block
    // ------------------------------------------------------------------

    /**
     * Execute action before main action processing.
     *
     * For agenda/agendalist contexts: clamp navigation date parameters so
     * the user cannot browse beyond the allowed maxDate.
     * For actioncard context: block access if the event's date exceeds maxDate.
     *
     * @param array  $parameters Array of parameters
     * @param object $object     Object
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int <0 on error, 0 on success, 1 to replace standard code
     */
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;

        $this->results = array();
        $this->resprints = '';

        $maxDate = $this->getMaxDate();
        if ($maxDate === null) {
            return 0;
        }

        $contexts = explode(':', $parameters['context']);

        // --- Calendar / list views: clamp navigation dates ---
        if (in_array('agenda', $contexts) || in_array('agendalist', $contexts)) {
            $this->clampDateParameters($maxDate);
        }

        // --- Event card: block access if event date beyond limit ---
        if (in_array('actioncard', $contexts) || in_array('globalcard', $contexts)) {
            if (!empty($object) && is_object($object) && property_exists($object, 'datep')) {
                if (!empty($object->datep) && $object->datep > $maxDate) {
                    $langs->load('agendalimit@agendalimit');
                    accessforbidden($langs->trans('AgendaLimitExceeded', dol_print_date($maxDate, 'day')));
                }
            }
        }

        return 0;
    }

    /**
     * Clamp all date-related GET/POST parameters so the resolved date
     * does not exceed $maxDate.
     *
     * @param int $maxDate Unix timestamp of maximum allowed date
     * @return void
     */
    private function clampDateParameters($maxDate)
    {
        global $langs;

        $maxYear  = (int) date('Y', $maxDate);
        $maxMonth = (int) date('m', $maxDate);
        $maxDay   = (int) date('d', $maxDate);
        $clamped  = false;

        // --- year / month / day navigation ---
        $year  = GETPOST('year', 'int');
        $month = GETPOST('month', 'int');
        $day   = GETPOST('day', 'int');

        if ($year > 0) {
            $navMonth = ($month > 0) ? $month : 1;
            $navDay   = ($day > 0) ? $day : 1;
            $navDate  = dol_mktime(0, 0, 0, $navMonth, $navDay, $year);

            $endOfMaxMonth = dol_mktime(23, 59, 59, $maxMonth, (int) date('t', $maxDate), $maxYear);

            if ($navDate > $endOfMaxMonth) {
                $_GET['year']  = $maxYear;
                $_POST['year'] = $maxYear;
                $_GET['month']  = $maxMonth;
                $_POST['month'] = $maxMonth;
                if ($day > 0) {
                    $_GET['day']  = $maxDay;
                    $_POST['day'] = $maxDay;
                }
                $clamped = true;
            }
        }

        // --- week ---
        $week = GETPOST('week', 'int');
        if ($week > 0 && $year > 0) {
            $weekDate = strtotime($year.'W'.sprintf('%02d', $week));
            if ($weekDate !== false && $weekDate > $maxDate) {
                $_GET['week']  = (int) date('W', $maxDate);
                $_POST['week'] = (int) date('W', $maxDate);
                $_GET['year']  = $maxYear;
                $_POST['year'] = $maxYear;
                $clamped = true;
            }
        }

        // --- date-select picker ---
        $dsYear = GETPOST('dateselectyear', 'int');
        if ($dsYear > 0) {
            $dsMonth = GETPOST('dateselectmonth', 'int');
            $dsDay   = GETPOST('dateselectday', 'int');
            $dsDate  = dol_mktime(0, 0, 0, ($dsMonth > 0 ? $dsMonth : 1), ($dsDay > 0 ? $dsDay : 1), $dsYear);
            if ($dsDate > $maxDate) {
                $_GET['dateselectyear']   = $maxYear;
                $_POST['dateselectyear']  = $maxYear;
                $_GET['dateselectmonth']  = $maxMonth;
                $_POST['dateselectmonth'] = $maxMonth;
                $_GET['dateselectday']    = $maxDay;
                $_POST['dateselectday']   = $maxDay;
                $clamped = true;
            }
        }

        // --- date-range filters (list view) ---
        $dateFilterPrefixes = array('datestart_dt', 'dateend_dt', 'search_datestart_dt', 'search_dateend_dt');
        foreach ($dateFilterPrefixes as $prefix) {
            $pfxYear = GETPOST($prefix.'year', 'int');
            if ($pfxYear > 0) {
                $pfxMonth = GETPOST($prefix.'month', 'int');
                $pfxDay   = GETPOST($prefix.'day', 'int');
                $pfxDate  = dol_mktime(0, 0, 0, ($pfxMonth > 0 ? $pfxMonth : 1), ($pfxDay > 0 ? $pfxDay : 1), $pfxYear);
                if ($pfxDate > $maxDate) {
                    $_GET[$prefix.'year']   = $maxYear;
                    $_POST[$prefix.'year']  = $maxYear;
                    $_GET[$prefix.'month']  = $maxMonth;
                    $_POST[$prefix.'month'] = $maxMonth;
                    $_GET[$prefix.'day']    = $maxDay;
                    $_POST[$prefix.'day']   = $maxDay;
                    $clamped = true;
                }
            }
        }

        if ($clamped) {
            $langs->load('agendalimit@agendalimit');
            setEventMessages($langs->trans('AgendaLimitExceeded', dol_print_date($maxDate, 'day')), null, 'warnings');
        }
    }

    // ------------------------------------------------------------------
    //  printFieldListFrom — SQL JOIN filter for calendar views
    // ------------------------------------------------------------------

    /**
     * Add a JOIN-based SQL filter for calendar event queries.
     *
     * index.php (month/week/day) calls printFieldListFrom but NOT
     * printFieldListWhere. We inject an INNER JOIN whose ON clause
     * filters out events with datep beyond the limit. The dummy
     * single-row subquery ensures the JOIN is always satisfied for
     * rows that pass the condition.
     *
     * Fires in: index.php (agenda), list.php (agendalist).
     * Harmless in list.php where printFieldListWhere already filters.
     *
     * @param array  $parameters Array of parameters
     * @param object $object     Object
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int 0 on success
     */
    public function printFieldListFrom($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;

        $this->resprints = '';

        $maxDate = $this->getMaxDate();
        if ($maxDate === null) {
            return 0;
        }

        $maxDateStr = date('Y-m-d H:i:s', $maxDate);
        $this->resprints = " INNER JOIN (SELECT 1 as agendalimit_ok) AS _agendalimit"
            ." ON (a.datep IS NULL OR a.datep <= '".$this->db->escape($maxDateStr)."')";

        return 0;
    }

    // ------------------------------------------------------------------
    //  printFieldListWhere — SQL WHERE filter for list view
    // ------------------------------------------------------------------

    /**
     * Add SQL WHERE filter for the agenda list view.
     *
     * list.php (agendalist) calls this hook. index.php does NOT.
     *
     * @param array  $parameters Array of parameters
     * @param object $object     Object
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int 0 on success
     */
    public function printFieldListWhere($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;

        $this->resprints = '';

        $maxDate = $this->getMaxDate();
        if ($maxDate === null) {
            return 0;
        }

        $maxDateStr = date('Y-m-d H:i:s', $maxDate);
        $this->resprints = " AND (a.datep IS NULL OR a.datep <= '".$this->db->escape($maxDateStr)."')";

        return 0;
    }

    // ------------------------------------------------------------------
    //  eventOptions — per-event rendering filter for calendar views
    // ------------------------------------------------------------------

    /**
     * Suppress rendering of individual events beyond the limit in
     * the month/week/day calendar (index.php).
     *
     * The printFieldListFrom JOIN already blocks DB events, but
     * non-DB events (birthdays, holidays, iCal imports) are added
     * to $eventarray after the SQL query. This hook catches those.
     *
     * Returning 1 tells Dolibarr to use $this->resprints (empty)
     * instead of the default event HTML.
     *
     * @param array  $parameters Array of parameters
     * @param object $object     The ActionComm event being rendered
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int 0 = default rendering, 1 = replace with resprints
     */
    public function eventOptions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;

        $maxDate = $this->getMaxDate();
        if ($maxDate === null) {
            return 0;
        }

        if (is_object($object) && !empty($object->datep) && $object->datep > $maxDate) {
            $this->resprints = '';
            return 1; // replace default rendering with empty output
        }

        return 0;
    }

    // ------------------------------------------------------------------
    //  formatEvent — per-event rendering filter for per-user view
    // ------------------------------------------------------------------

    /**
     * Suppress rendering of events beyond the limit in the
     * per-user weekly view (peruser.php).
     *
     * peruser.php has neither printFieldListFrom nor
     * printFieldListWhere, so this rendering hook is the only
     * enforcement point (besides navigation clamping in doActions).
     *
     * @param array  $parameters Array of parameters
     * @param object $object     The ActionComm event being rendered
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int 0 = default rendering, 1 = replace with resprints
     */
    public function formatEvent($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user;

        $maxDate = $this->getMaxDate();
        if ($maxDate === null) {
            return 0;
        }

        if (is_object($object) && !empty($object->datep) && $object->datep > $maxDate) {
            $this->resprints = '';
            return 1;
        }

        return 0;
    }

    // ------------------------------------------------------------------
    //  formObjectOptions — info banner on event card
    // ------------------------------------------------------------------

    /**
     * Show info banner when limit is active.
     *
     * @param array  $parameters Array of parameters
     * @param object $object     Object
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int 0 on success
     */
    public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;

        $this->resprints = '';

        $maxDate = $this->getMaxDate();
        if ($maxDate !== null) {
            $langs->load('agendalimit@agendalimit');
            $this->resprints = '<div class="info">';
            $this->resprints .= $langs->trans('AgendaLimitActiveUntil', dol_print_date($maxDate, 'day'));
            $this->resprints .= '</div>';
        }

        return 0;
    }

    // ------------------------------------------------------------------
    //  printFieldListFooter — limit notice at bottom of lists
    // ------------------------------------------------------------------

    /**
     * Show limit notice at bottom of event lists.
     *
     * @param array  $parameters Array of parameters
     * @param object $object     Object
     * @param string $action     Action
     * @param object $hookmanager Hook manager
     * @return int 0 on success
     */
    public function printFieldListFooter($parameters, &$object, &$action, $hookmanager)
    {
        global $conf, $user, $langs;

        $this->resprints = '';

        $maxDate = $this->getMaxDate();
        if ($maxDate !== null) {
            $langs->load('agendalimit@agendalimit');
            $this->resprints = '<tr class="liste_total">';
            $this->resprints .= '<td colspan="10" class="center">';
            $this->resprints .= '<span class="opacitymedium">';
            $this->resprints .= img_warning().' '.$langs->trans('AgendaLimitActiveUntil', dol_print_date($maxDate, 'day'));
            $this->resprints .= '</span>';
            $this->resprints .= '</td></tr>';
        }

        return 0;
    }
}
