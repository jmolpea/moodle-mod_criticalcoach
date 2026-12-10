<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Settings form of an AI Critical Coach activity.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');
require_once($CFG->dirroot . '/mod/criticalcoach/lib.php');

use mod_criticalcoach\ai\factory;
use mod_criticalcoach\local\grading;
use mod_criticalcoach\local\work_sources;
use mod_criticalcoach\rag\indexer;

/**
 * Settings form of the activity.
 */
class mod_criticalcoach_mod_form extends moodleform_mod {
    /**
     * Defines the form.
     */
    public function definition() {
        global $CFG;
        $mform = $this->_form;
        $component = 'mod_criticalcoach';

        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', empty($CFG->formatstringstriptags) ? PARAM_CLEANHTML : PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $this->standard_intro_elements();

        // The coach.
        $mform->addElement('header', 'coachheader', get_string('coachheader', $component));
        $mform->setExpanded('coachheader');
        $label = get_string('coachinstructions', $component);
        $mform->addElement('textarea', 'coachinstructions', $label, ['rows' => 6, 'cols' => 80]);
        $mform->setType('coachinstructions', PARAM_TEXT);
        $mform->addHelpButton('coachinstructions', 'coachinstructions', $component);

        $mform->addElement('select', 'langmode', get_string('langmode', $component), [
            'participant' => get_string('langmode_participant', $component),
            'fixed' => get_string('langmode_fixed', $component),
        ]);
        $mform->setDefault('langmode', 'participant');
        $mform->addHelpButton('langmode', 'langmode', $component);
        $mform->addElement('select', 'fixedlang', get_string('fixedlang', $component), $this->language_options());
        $mform->setDefault('fixedlang', 'en');
        $mform->hideIf('fixedlang', 'langmode', 'neq', 'fixed');
        $mform->addHelpButton('fixedlang', 'fixedlang', $component);

        $mform->addElement('select', 'model', get_string('model', $component), $this->model_options());
        $mform->setDefault('model', '');
        $mform->addHelpButton('model', 'model', $component);

        $mform->addElement('textarea', 'disclaimer', get_string('disclaimer', $component), ['rows' => 3, 'cols' => 80]);
        $mform->setType('disclaimer', PARAM_TEXT);
        $mform->setDefault('disclaimer', get_string('disclaimer_default', $component));
        $mform->addHelpButton('disclaimer', 'disclaimer', $component);

        // Critical questions.
        $mform->addElement('header', 'questionsheader', get_string('questionsheader', $component));
        $mform->setExpanded('questionsheader');
        $mform->addElement('select', 'questionorder', get_string('questionorder', $component), [
            'importance' => get_string('questionorder_importance', $component),
            'teacher' => get_string('questionorder_teacher', $component),
        ]);
        $mform->setDefault('questionorder', 'importance');
        $mform->addHelpButton('questionorder', 'questionorder', $component);
        $numbers = array_combine(range(1, 20), range(1, 20));
        $mform->addElement('select', 'maxquestions', get_string('maxquestions', $component), $numbers);
        $mform->setDefault('maxquestions', 5);
        $mform->addHelpButton('maxquestions', 'maxquestions', $component);
        $this->add_blocks();

        // Knowledge base.
        $mform->addElement('header', 'knowledgeheader', get_string('knowledgeheader', $component));
        $mform->setExpanded('knowledgeheader');
        $mform->addElement('static', 'indexstatusinfo', get_string('indexstatus', $component), $this->index_status());
        $mform->addElement(
            'filemanager',
            'knowledgefiles',
            get_string('knowledgefiles', $component),
            null,
            criticalcoach_knowledge_options()
        );
        $mform->addRule('knowledgefiles', null, 'required', null, 'client');
        $mform->addHelpButton('knowledgefiles', 'knowledgefiles', $component);
        $mform->addElement('textarea', 'rubrictext', get_string('rubrictext', $component), ['rows' => 6, 'cols' => 80]);
        $mform->setType('rubrictext', PARAM_TEXT);
        $mform->addHelpButton('rubrictext', 'rubrictext', $component);

        // The work.
        $mform->addElement('header', 'workheader', get_string('workheader', $component));
        $mform->addElement('select', 'worksource', get_string('worksource', $component), [
            'both' => get_string('worksource_both', $component),
            'text' => get_string('worksource_text', $component),
            'file' => get_string('worksource_file', $component),
        ]);
        $mform->setDefault('worksource', 'both');
        $mform->addHelpButton('worksource', 'worksource', $component);
        $mform->addElement('select', 'importcmid', get_string('importcmid', $component), $this->activity_options(true));
        $mform->addHelpButton('importcmid', 'importcmid', $component);
        $mform->addElement('select', 'maxattempts', get_string('maxattempts', $component), [
            1 => get_string('maxattempts_one', $component),
            0 => get_string('maxattempts_unlimited', $component),
        ]);
        $mform->setDefault('maxattempts', 1);
        $mform->addHelpButton('maxattempts', 'maxattempts', $component);

        // Closing.
        $mform->addElement('header', 'closingheader', get_string('closingheader', $component));
        $mform->addElement('textarea', 'closingmessage', get_string('closingmessage', $component), ['rows' => 3, 'cols' => 80]);
        $mform->setType('closingmessage', PARAM_TEXT);
        $mform->addHelpButton('closingmessage', 'closingmessage', $component);
        $mform->addElement('select', 'nextcmid', get_string('nextcmid', $component), $this->activity_options(false));
        $mform->addHelpButton('nextcmid', 'nextcmid', $component);

        // Voice and avatar.
        $mform->addElement('header', 'voiceheader', get_string('voiceheader', $component));
        $mform->addElement('selectyesno', 'allowmic', get_string('allowmic', $component));
        $mform->setDefault('allowmic', 1);
        $mform->addHelpButton('allowmic', 'allowmic', $component);
        $mform->addElement('selectyesno', 'readaloud', get_string('readaloud', $component));
        $mform->setDefault('readaloud', 1);
        $mform->addHelpButton('readaloud', 'readaloud', $component);
        $mform->addElement('select', 'autoplay', get_string('autoplay', $component), [
            1 => get_string('autoplay_auto', $component),
            0 => get_string('autoplay_button', $component),
        ]);
        $mform->setDefault('autoplay', 1);
        $mform->hideIf('autoplay', 'readaloud', 'eq', 0);
        $mform->addHelpButton('autoplay', 'autoplay', $component);
        $mform->addElement('filemanager', 'avataridle', get_string('avataridle', $component), null, criticalcoach_avatar_options());
        $mform->addHelpButton('avataridle', 'avataridle', $component);
        $mform->addElement(
            'filemanager',
            'avatartalking',
            get_string('avatartalking', $component),
            null,
            criticalcoach_avatar_options()
        );
        $mform->addHelpButton('avatartalking', 'avatartalking', $component);
        $mform->addElement('text', 'avataralt', get_string('avataralt', $component), ['size' => '64']);
        $mform->setType('avataralt', PARAM_TEXT);
        $mform->addRule('avataralt', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->addHelpButton('avataralt', 'avataralt', $component);

        // Grade.
        $this->standard_grading_coursemodule_elements();
        $mform->setDefault('grade', 0);
        $mform->addElement('select', 'grademode', get_string('grademode', $component), [
            grading::MODE_AIREVIEW => get_string('grademode_aireview', $component),
            grading::MODE_AI => get_string('grademode_ai', $component),
            grading::MODE_MANUAL => get_string('grademode_manual', $component),
            grading::MODE_COMPLETION => get_string('grademode_completion', $component),
        ]);
        $mform->setDefault('grademode', grading::MODE_AIREVIEW);
        $mform->addHelpButton('grademode', 'grademode', $component);
        $mform->hideIf('grademode', 'grade[modgrade_type]', 'eq', 'none');
        $mform->addElement('textarea', 'gradingcriteria', get_string('gradingcriteria', $component), ['rows' => 5, 'cols' => 80]);
        $mform->setType('gradingcriteria', PARAM_TEXT);
        $mform->addHelpButton('gradingcriteria', 'gradingcriteria', $component);
        $mform->hideIf('gradingcriteria', 'grade[modgrade_type]', 'eq', 'none');
        $mform->hideIf('gradingcriteria', 'grademode', 'in', [grading::MODE_MANUAL, grading::MODE_COMPLETION]);

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Adds the repeatable blocks of critical questions.
     */
    protected function add_blocks(): void {
        global $DB;
        $mform = $this->_form;
        $component = 'mod_criticalcoach';
        $count = $this->_instance ? $DB->count_records('criticalcoach_blocks', ['criticalcoachid' => $this->_instance]) : 0;

        $elements = [
            $mform->createElement('html', '<hr>'),
            $mform->createElement('hidden', 'blockid', 0),
            $mform->createElement('text', 'blockfocus', get_string('blockfocus', $component), ['size' => '64']),
            $mform->createElement(
                'textarea',
                'blockguidance',
                get_string('blockguidance', $component),
                ['rows' => 4, 'cols' => 80]
            ),
            $mform->createElement('text', 'blockorder', get_string('blockorder', $component), ['size' => '4']),
        ];
        $options = [
            'blockid' => ['type' => PARAM_INT],
            'blockfocus' => ['type' => PARAM_TEXT, 'helpbutton' => ['blockfocus', $component]],
            'blockguidance' => ['type' => PARAM_TEXT, 'helpbutton' => ['blockguidance', $component]],
            'blockorder' => ['type' => PARAM_INT, 'default' => '{no}', 'helpbutton' => ['blockorder', $component]],
        ];
        $this->repeat_elements(
            $elements,
            max(1, $count),
            $options,
            'blockrepeats',
            'blockadd',
            1,
            get_string('blockadd', $component),
            true
        );
    }

    /**
     * Models the activity can use: the default of the site and the ones the
     * administrator offers for the provider in use.
     *
     * @return array Model id => label; the empty id is the default of the site.
     */
    protected function model_options(): array {
        $names = ['openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'gemini' => 'Google Gemini'];
        $options = ['' => get_string('model_default', 'mod_criticalcoach', [
            'provider' => $names[factory::provider_name()],
            'model' => factory::default_model(),
        ])];
        foreach (factory::allowed_models() as $model) {
            $options[$model] = $model;
        }
        return $options;
    }

    /**
     * Languages the coach can be fixed to.
     *
     * Every language is offered, installed in the site or not: the coach can
     * write in any of them, and only the fixed texts of the chat need a
     * language pack.
     *
     * @return array Code => name.
     */
    protected function language_options(): array {
        $languages = get_string_manager()->get_list_of_languages();
        foreach (get_string_manager()->get_list_of_translations() as $code => $name) {
            $languages[$code] = $name;
        }
        core_collator::asort($languages);
        return $languages;
    }

    /**
     * Activities of the course for the selectors.
     *
     * @param bool $sources True for the activities work can be imported from; false for any activity.
     * @return array Course module id => name.
     */
    protected function activity_options(bool $sources): array {
        $options = [0 => get_string($sources ? 'importcmid_none' : 'nextcmid_none', 'mod_criticalcoach')];
        $current = $this->_cm ? (int)$this->_cm->id : 0;
        $modnames = work_sources::modnames();
        foreach (get_fast_modinfo($this->get_course())->get_cms() as $cm) {
            if ((int)$cm->id === $current || $cm->deletioninprogress) {
                continue;
            }
            if ($sources && !in_array($cm->modname, $modnames, true)) {
                continue;
            }
            $options[$cm->id] = $cm->get_formatted_name() . ' (' . $cm->get_module_type_name() . ')';
        }
        return $options;
    }

    /**
     * State of the knowledge base, with the link to index it again.
     *
     * @return string HTML.
     */
    protected function index_status(): string {
        global $DB, $OUTPUT;
        if (!$this->_instance) {
            return get_string('indexstatus_new', 'mod_criticalcoach');
        }
        $instance = $DB->get_record('criticalcoach', ['id' => $this->_instance], 'id, indexstatus, indexerror, timeindexed');
        $data = [
            'status' => get_string('indexstatus_' . $instance->indexstatus, 'mod_criticalcoach'),
            'iserror' => $instance->indexstatus === indexer::STATUS_ERROR,
            'isready' => $instance->indexstatus === indexer::STATUS_READY,
            'message' => (string)$instance->indexerror,
            'time' => $instance->timeindexed ? userdate($instance->timeindexed) : '',
            'chunks' => $DB->count_records('criticalcoach_chunks', ['criticalcoachid' => $instance->id]),
            'reindexurl' => (new moodle_url('/mod/criticalcoach/reindex.php', [
                'id' => $this->_cm->id,
                'sesskey' => sesskey(),
            ]))->out(false),
        ];
        return $OUTPUT->render_from_template('mod_criticalcoach/index_status', $data);
    }

    /**
     * Loads the files and the blocks into the form.
     *
     * @param array $defaultvalues Values of the form.
     */
    public function data_preprocessing(&$defaultvalues) {
        global $DB;
        $contextid = $this->context && $this->_instance ? $this->context->id : null;

        $draftid = file_get_submitted_draft_itemid('knowledgefiles');
        file_prepare_draft_area($draftid, $contextid, 'mod_criticalcoach', 'knowledge', 0, criticalcoach_knowledge_options());
        $defaultvalues['knowledgefiles'] = $draftid;
        foreach (['avataridle', 'avatartalking'] as $area) {
            $draftid = file_get_submitted_draft_itemid($area);
            file_prepare_draft_area($draftid, $contextid, 'mod_criticalcoach', $area, 0, criticalcoach_avatar_options());
            $defaultvalues[$area] = $draftid;
        }

        if ($this->_instance) {
            $index = 0;
            $blocks = $DB->get_records('criticalcoach_blocks', ['criticalcoachid' => $this->_instance], 'sortorder, id');
            foreach ($blocks as $block) {
                $defaultvalues["blockid[$index]"] = $block->id;
                $defaultvalues["blockfocus[$index]"] = $block->focus;
                $defaultvalues["blockguidance[$index]"] = $block->guidance;
                $defaultvalues["blockorder[$index]"] = $block->sortorder;
                $index++;
            }
        }
    }

    /**
     * Adds the custom completion rule.
     *
     * @return string[] Names of the added elements.
     */
    public function add_completion_rules() {
        $mform = $this->_form;
        $name = 'completionfinished' . $this->get_suffix();
        $mform->addElement('advcheckbox', $name, '', get_string('completionfinished', 'mod_criticalcoach'));
        $mform->setDefault($name, 1);
        return [$name];
    }

    /**
     * Tells whether the custom completion rule is enabled.
     *
     * @param array $data Form data.
     * @return bool
     */
    public function completion_rule_enabled($data) {
        return !empty($data['completionfinished' . $this->get_suffix()]);
    }

    /**
     * Validates the form.
     *
     * @param array $data Form data.
     * @param array $files Files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        global $USER;
        $errors = parent::validation($data, $files);

        $hasblock = false;
        foreach ((array)($data['blockfocus'] ?? []) as $focus) {
            $hasblock = $hasblock || trim((string)$focus) !== '';
        }
        if (!$hasblock) {
            $errors['blockfocus[0]'] = get_string('error_noblocks', 'mod_criticalcoach');
        }

        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);
        $draft = $fs->get_area_files($usercontext->id, 'user', 'draft', (int)($data['knowledgefiles'] ?? 0), 'id', false);
        if (empty($draft)) {
            $errors['knowledgefiles'] = get_string('error_noknowledge', 'mod_criticalcoach');
        }
        return $errors;
    }
}
