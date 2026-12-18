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
 * English language strings.
 *
 * @package    mod_saberpro
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['modulename'] = 'SaberPro simulation';
$string['modulenameplural'] = 'SaberPro simulations';
$string['pluginname'] = 'SaberPro simulation';
$string['pluginadministration'] = 'SaberPro simulation administration';
$string['modulename_help'] = 'A SaberPro mock exam gathers all the preparation of a course in one activity: a diagnostic with every competency and timed modules, short quizzes and gym with bank questions, a personalised AI challenge and a final mock exam. The dashboard is shown on the course page and the results panel gathers everything by competency. It is diagnostic practice: it does not produce a formal grade.';

$string['saberpro:addinstance'] = 'Add a new SaberPro simulation';
$string['saberpro:view'] = 'View a SaberPro simulation';
$string['saberpro:attempt'] = 'Attempt a SaberPro simulation';

$string['saberproname'] = 'Activity name';
$string['saberprosettings'] = 'Simulation settings';
$string['questionsperattempt'] = 'Questions per attempt';
$string['questionsperattempt_help'] = 'How many questions each attempt has. The exam is organised in blocks (groups of questions sharing a text, table or chart, and single questions) according to the structure and resources set by the competency agent. A high number takes longer to generate and uses more of the AI daily quota.';
$string['nocompetenciesavailable'] = 'No competency has an active agent with enabled resources yet. Ask an administrator to configure one under SaberPro RAG - Agents before adding this activity.';

// Block-based exam: waiting screen and block headings.
$string['buildingdesigntitle'] = 'We are designing your practice test';
$string['buildingdesignmessage'] = 'First the exam structure is defined: which texts, tables and charts it uses and what they are about. Then each block of questions is generated.';
$string['buildingdesignstep'] = 'Designing the structure...';
$string['buildinggeneratestep'] = 'Generating the question blocks';
$string['blockgroup_text'] = 'Answer questions {$a->first} to {$a->last} based on the following text';
$string['blockgroup_table'] = 'Answer questions {$a->first} to {$a->last} based on the following table';
$string['blockgroup_chart'] = 'Answer questions {$a->first} to {$a->last} based on the following chart';
$string['blockgroup_other'] = 'Answer questions {$a->first} to {$a->last} based on the following information';
$string['readother'] = 'Analyse the following information';
$string['stimulusregion'] = 'Material to answer from';
$string['navblock'] = 'Questions {$a->first} to {$a->last}';
$string['codelanguage'] = 'Language: {$a}';
$string['viewdatatable'] = 'View the data as a table';
$string['seestimulus_text'] = 'See the text';
$string['seestimulus_table'] = 'See the table';
$string['seestimulus_chart'] = 'See the chart';
$string['seestimulus_other'] = 'See the information';
$string['backtoquestion'] = 'Back to question';
$string['scrollhinttable'] = 'Swipe the table sideways to see all of it';
$string['scrollhintcode'] = 'Swipe the code sideways to see all of it';
$string['valuecolumn'] = 'Value';
$string['privacy:metadata:saberpro_attempt_block'] = 'A block of an attempt: the stimulus (text, table, chart...) shared by one or more questions.';
$string['privacy:metadata:saberpro_attempt_block:recurso'] = 'The stimulus type of the block.';
$string['privacy:metadata:saberpro_attempt_block:plan'] = 'The block design: topic and evidence of each question.';
$string['privacy:metadata:saberpro_attempt_block:estimulo'] = 'The generated stimulus of the block.';

$string['viewintrotext'] = 'This activity generates a practice simulation for the competency: {$a}.';
$string['startattempt'] = 'Start simulation';
$string['noattemptcapability'] = 'You do not have permission to attempt this activity.';

$string['buildingmessage'] = 'Every question is generated right now, just for you. It usually takes less than a minute.';
$string['buildingprogress'] = 'Questions generated: {$a}';
$string['buildingtitle'] = 'We are building your simulation';
$string['buildingprogresslabel'] = 'Questions ready';
$string['buildinglongwaittitle'] = 'This is taking longer than usual';
$string['buildinglongwait'] = 'This can happen when the AI service is under high demand. You can safely close this page: we will send you a Moodle notification as soon as your simulation is ready.';
$string['backtocourse'] = 'Back to course';
$string['backtoactivity'] = 'Back to the activity';
$string['attempterrorhelp'] = 'It was a temporary problem with the service that generates the questions, not something you did. You can try again in a few minutes.';
$string['technicaldetail'] = 'Technical detail';
$string['attempterror'] = 'We could not build your practice test this time.';
$string['retryattempt'] = 'Try again';
$string['submitanswer'] = 'Submit answer';
$string['correct'] = 'Correct';
$string['incorrect'] = 'Incorrect';
$string['yourchoicewas'] = 'Your answer:';
$string['correctwas'] = 'the correct answer was';
$string['attemptcompletedmessage'] = 'You have answered all the questions in this attempt.';
$string['readfirst'] = 'Read the following text before answering';
$string['yourscore'] = 'Your result: {$a}';
$string['reviewweakareas'] = 'Your performance by evidence in this attempt (this is diagnostic, not a grade)';

$string['examprogress'] = 'Answered {$a->answered} of {$a->total}';
$string['correctsofar'] = 'Correct: {$a}';
$string['questionnavigation'] = 'Question navigation';
$string['questionxofy'] = 'Question {$a->number} of {$a->total}';
$string['statuspending'] = 'Not answered';
$string['statuscorrect'] = 'Correct';
$string['statusincorrect'] = 'Incorrect';
$string['readtable'] = 'Analyse the following table';
$string['readchart'] = 'Look at the following chart';
$string['selectoptionhint'] = 'Select an option to continue';
$string['youranswer'] = 'Your answer';
$string['correctanswer'] = 'Correct answer';
$string['whyfeedback'] = 'Why';
$string['evidenceassessed'] = 'Evidence assessed: {$a}';

$string['resulttitle'] = 'Your result';
$string['correctanswersof'] = '{$a->correct} of {$a->total} answers correct';
$string['bandexcellent'] = 'Excellent work';
$string['bandexcellenttext'] = 'You master most of the evidences assessed. Keep practising to hold that level.';
$string['bandgood'] = 'You are on the right track';
$string['bandgoodtext'] = 'You have a solid base. If you reinforce the flagged evidences, you will see the difference in your next attempt.';
$string['bandweak'] = 'Some topics need reinforcement';
$string['bandweaktext'] = 'Review the explanation of each question and practise the flagged evidences. Every attempt gets you closer to your goal.';
$string['kpicorrect'] = 'Correct';
$string['kpiincorrect'] = 'Incorrect';
$string['kpievidences'] = 'Evidences assessed';
$string['performancebyevidence'] = 'Performance by evidence';
$string['performancebyevidencehelp'] = 'Percentage of correct answers for each evidence assessed in this simulation.';
$string['chartaria'] = 'Bar chart with the percentage of correct answers per evidence in this simulation';
$string['toreinforce'] = 'To reinforce';
$string['yourstrengths'] = 'Your strengths';
$string['noweakareas'] = 'No evidence fell below 50%. Well done!';
$string['nostrongareas'] = 'No evidence mastered in this attempt yet. Keep practising!';
$string['answermap'] = 'Answer map';
$string['answermaphelp'] = 'Tap a number to jump to that question and review its explanation.';
$string['newattempt'] = 'Take another simulation';
$string['reviewanswers'] = 'Review your answers';

$string['heroeyebrow'] = 'Saber Pro simulation';
$string['herotext'] = 'Questions generated for you with artificial intelligence, aligned with the ICFES evidence-centred assessment model. Practise at your own pace and discover what to reinforce.';
$string['factquestions'] = '{$a} questions';
$string['factfeedback'] = 'Instant feedback';
$string['factdiagnostic'] = 'Diagnostic, not graded';
$string['continueattempt'] = 'Continue simulation';
$string['attemptinprogress'] = 'You have a simulation in progress';
$string['howitworks'] = 'How it works';
$string['howitworkshelp'] = 'Three steps to practise with new questions on every attempt.';
$string['step1title'] = 'Generate your test';
$string['step1text'] = 'We create new questions for you every time you start a simulation.';
$string['step2title'] = 'Answer and learn';
$string['step2text'] = 'After each answer you see whether you got it right and why.';
$string['step3title'] = 'Track your progress';
$string['step3text'] = 'When you finish you see your performance by evidence and what to reinforce.';
$string['yourprogress'] = 'Your progress';
$string['resultbyattempt'] = 'Result per simulation';
$string['yourprogresshelp'] = 'Percentage of correct answers in each completed simulation in this activity.';
$string['progresschartaria'] = 'Line chart with the percentage of correct answers in each completed simulation';
$string['progressneedsmore'] = 'Complete another simulation to see your progress in a chart.';
$string['lastresult'] = 'Last result';
$string['bestresult'] = 'Best result';
$string['completedattempts'] = 'Completed simulations';

$string['viewreport'] = 'View results report';
$string['reportintro'] = 'Which evidences the course struggles with the most, and the detail by student - this is diagnostic, not a grade.';
$string['noreportdatayet'] = 'No student has completed attempts in this activity yet.';
$string['summarybyevidence'] = 'Summary by evidence (whole course)';
$string['commonerrorsincourse'] = 'Most common errors in the course';
$string['errorcount'] = 'Times recorded';
$string['detailbystudent'] = 'Detail by student';
$string['studentsummaryintro'] = 'One summary row per student - use "View details" for the full per-evidence breakdown of each one, instead of every record mixed into a single table.';
$string['evidence'] = 'Evidence';
$string['studentswhoattempted'] = 'Students who attempted it';
$string['successrate'] = 'Success rate';
$string['studentsstruggling'] = 'Students struggling (low mastery)';
$string['student'] = 'Student';
$string['attempts'] = 'Attempts (correct/total)';
$string['mastery'] = 'Mastery';
$string['lastdiagnostic'] = 'Last diagnostic';
$string['noaccess'] = 'This attempt does not belong to you.';
$string['questionsomittedmessage'] = 'One or more questions were automatically skipped because their table or chart could not be displayed. They do not count towards your result.';

$string['evidencesevaluated'] = 'Evidences evaluated';
$string['overallaccuracy'] = 'Overall accuracy';
$string['weakestevidence'] = 'Weakest evidence';
$string['viewdetails'] = 'View details';
$string['backtoreport'] = 'Back to report';
$string['reportforstudent'] = 'Report for {$a}';
$string['nodataforstudent'] = 'This student has no recorded data for this competency.';
$string['studentattempts'] = 'Attempts in this activity';
$string['attemptdate'] = 'Date';
$string['scorelabel'] = 'Score';
$string['statuslabel'] = 'Status';

$string['reporttitle'] = 'Course results';
$string['factparticipants'] = '{$a} participating students';
$string['factcompleted'] = '{$a} completed simulations';
$string['kpiparticipants'] = 'Participating students';
$string['kpicompleted'] = 'Completed simulations';
$string['kpicourseaccuracy'] = 'Course average accuracy';
$string['kpineedsupport'] = 'Need support';
$string['kpineedsupportsub'] = 'Overall accuracy below 50%';
$string['coursedistribution'] = 'Course distribution';
$string['coursedistributionhelp'] = 'Students grouped by their overall accuracy.';
$string['bandsupport'] = 'Needs support';
$string['bandsupportrange'] = 'Below 50%';
$string['bandprogress'] = 'In progress';
$string['bandprogressrange'] = 'Between 50% and 74%';
$string['bandmastery'] = 'Good mastery';
$string['bandmasteryrange'] = '75% or more';
$string['summarybyevidencehelp'] = 'Course accuracy for each evidence, from weakest to strongest.';
$string['evidencechartaria'] = 'Bar chart with the course accuracy per evidence';
$string['commonerrorshelp'] = 'Error type of the last recorded mistake in each evidence, added up across all students. Shows what is worth working on in class.';
$string['noerrorsyet'] = 'No errors recorded in the course yet.';
$string['errorshare'] = '{$a}% of errors';
$string['searchstudent'] = 'Search student by name';
$string['filterlabel'] = 'Filter by level';
$string['filterall'] = 'All';
$string['showingstudents'] = 'Showing {$a->shown} of {$a->total} students';
$string['nostudentsmatch'] = 'No student matches the search or filter.';
$string['studentmeta'] = '{$a->count} simulations · last {$a->date}';
$string['studentmetanone'] = 'No completed simulations';
$string['level'] = 'Level';
$string['studenteyebrow'] = 'Student detail';
$string['lastactivity'] = 'Last activity: {$a}';
$string['kpiavgmastery'] = 'Average mastery';
$string['studentprogresshelp'] = 'Accuracy in each completed simulation in this activity.';
$string['studentprogressneedsmore'] = 'Once two or more simulations are completed, the trend will appear here.';
$string['priorities'] = 'Reinforcement priorities';
$string['prioritieshelp'] = 'Evidences with mastery below 50%, from weakest to strongest.';
$string['nopriorities'] = 'No evidence is below 50%.';
$string['masterybyevidence'] = 'Mastery by evidence';
$string['masterybyevidencehelp'] = 'Accumulated mastery across all simulations of this competency, from weakest to strongest evidence.';
$string['masterychartaria'] = 'Bar chart with the student mastery per evidence';
$string['attemptstatus_pending'] = 'Generating';
$string['attemptstatus_ready'] = 'In progress';
$string['attemptstatus_completed'] = 'Completed';
$string['attemptstatus_error'] = 'Failed';

$string['quotadeferredattempt'] = 'The current generation limit was reached, this will retry automatically {$a}. You do not need to do anything - come back later or wait for the notification.';
$string['notifready_subject'] = 'Your "{$a}" simulation is ready';
$string['notifready_body'] = 'All the questions for your "{$a}" simulation have been generated. Enter the activity whenever you like to attempt it.';
$string['notiffailed_subject'] = 'We could not generate your "{$a}" simulation';
$string['notiffailed_body'] = 'We could not finish generating the questions for your "{$a}" simulation after several attempts. Enter the activity to try again.';

$string['privacy:metadata:saberpro_attempt'] = 'One practice attempt made by a student.';
$string['privacy:metadata:saberpro_attempt:userid'] = 'The id of the user who made the attempt.';
$string['privacy:metadata:saberpro_attempt:status'] = 'The attempt status (pending, ready, completed, error).';
$string['privacy:metadata:saberpro_attempt:timestarted'] = 'The time the attempt started.';
$string['privacy:metadata:saberpro_attempt:timefinished'] = 'The time the attempt was completed.';
$string['privacy:metadata:saberpro_attempt_item'] = 'One question answered within an attempt.';
$string['privacy:metadata:saberpro_attempt_item:questionpayload'] = 'The generated question, options and feedback.';
$string['privacy:metadata:saberpro_attempt_item:chosenoption'] = 'The option chosen by the student.';
$string['privacy:metadata:saberpro_attempt_item:iscorrect'] = 'Whether the chosen option was correct.';
$string['privacy:metadata:saberpro_attempt_item:timeanswered'] = 'The time the question was answered.';
$string['privacy:metadata:saberpro_rag_engine'] = 'A generic topic anchor for the attempt\'s competency is sent to Google Gemini and Supabase to generate and retrieve reference material. No personally identifiable student data is sent.';
$string['privacy:metadata:saberpro_rag_engine:competencytag'] = 'The competency tag used to request generation.';

// --- Exam level (Saber TyT / Saber Pro) and target difficulty ---
$string['examlevel'] = 'Exam level';
$string['examlevel_help'] = 'Saber TyT (technical and technological programme students) or Saber Pro (professional undergraduate). The level changes the kind of material, the register, the available resources, the cognitive demand and the difficulty mix of the questions.';
$string['dificultad'] = 'Demand';
$string['dificultad_help'] = 'Shifts the difficulty mix of the level: Introductory puts more basic questions, Standard uses the level\'s mix and Demanding puts more highly difficult questions. Difficulty is always relative to the level.';
$string['examlevelbadge'] = '{$a->level} · {$a->preset} demand';
$string['difficultyreport'] = 'Accuracy by target difficulty';
$string['difficultyreporthelp'] = 'Compares the difficulty the system assigned to each question when designing the exam with the students\' actual accuracy (only attempts of the activity\'s current level).';
$string['difficultycol'] = 'Target difficulty';
$string['difficultyquestions'] = 'Questions answered';
$string['difficultynote_ok'] = 'Accuracy drops as difficulty rises: the agent\'s difficulty levers are working.';
$string['difficultynote_check'] = 'Accuracy does not drop as difficulty rises. It is worth reviewing the agent\'s difficulty levers (RAG SaberPro engine - Agents) and the clarity of the questions\' keys.';
$string['difficultynote_few'] = 'There are still too few answers to compare (at least 5 per difficulty are needed). Difficulty is a target set by the system when designing the exam, not a measurement.';
$string['privacy:metadata:saberpro_attempt:examlevel'] = 'The exam level (TyT or Pro) of the attempt.';
$string['privacy:metadata:saberpro_attempt:dificultad'] = 'The demand setting of the activity when the attempt was made.';
$string['privacy:metadata:saberpro_attempt_item:dificultad'] = 'The target difficulty (1 to 3) of the question.';
$string['privacy:metadata:saberpro_rag_engine:examlevel'] = 'The exam level (TyT or Pro) used to request the generation.';

// V3: centralised mock exam, student route, timed modules and question bank.
$string['saberpro:viewreports'] = 'View the mock exam results panel';
$string['saberpro:viewglobalreport'] = 'View the site-wide mock exam report';
$string['cachedef_teacherhub'] = 'Teacher dashboard figures per mock exam';
$string['cachedef_globalreport'] = 'Site-wide mock exam report rows';
$string['task_importbank'] = 'Load the question bank with the already generated questions';
$string['task_closeoverdue'] = 'Close exam modules whose time ran out';
$string['task_refreshaggregates'] = 'Recompute the results panel aggregates';
$string['banknotready'] = 'The question bank tables do not exist yet (upgrade local_saberpro_rag).';
$string['defaultname'] = 'Saber mock exam';
$string['allcompetencies'] = 'All competencies';
$string['alllevels'] = 'All levels';
$string['competency'] = 'Competency';
$string['continue'] = 'Continue';
$string['review'] = 'Review';
$string['inprogress'] = 'In progress';
$string['notstarted'] = 'Not started';
$string['notyet'] = 'No data';
$string['practiced'] = 'Practised';
$string['activitytype'] = 'Activity';
$string['recentactivity'] = 'Recent activity';

// Modes.
$string['mode_diagnostico'] = 'Diagnostic';
$string['mode_real'] = 'Full mock exam';
$string['mode_final'] = 'Final mock exam';
$string['mode_corto'] = 'Short quiz';
$string['mode_gimnasio'] = 'Gym';
$string['mode_reto'] = 'AI challenge';
$string['continuecorto'] = 'Continue short quiz';
$string['continuegym'] = 'Continue gym';
$string['continuereto'] = 'Continue challenge';

// Student dashboard.
$string['hubgreeting'] = 'Hi, {$a}. This is your mock exam: all your competencies, your progress and your next step in one place.';
$string['nextstep'] = 'Your next step';
$string['overallmastery'] = 'Overall mastery';
$string['factcompetencies'] = '{$a} competencies';
$string['factpractice'] = '{$a} questions practised';
$string['yourroute'] = 'Your route';
$string['yourcompetencies'] = 'Your competencies';
$string['toreinforcex'] = 'To reinforce: {$a}';
$string['viewcompetency'] = 'View details';
$string['realtitle'] = 'Full timed mock exam';
$string['realtext'] = 'Take all competencies again with time limits, like on exam day. You have {$a} left.';
$string['step_diag'] = 'Diagnostic';
$string['step_train'] = 'Training';
$string['step_reto'] = 'Personalised AI challenge';
$string['step_final'] = 'Final mock exam';
$string['step_diag_text'] = 'A real exam with the {$a} competencies, timed per module. It measures your starting point.';
$string['step_train_text'] = 'Short quizzes and gym per competency: the gym gives you more of what you fail. You have answered {$a} questions.';
$string['step_reto_open'] = 'Available in: {$a}. An AI-built exam for what you find hardest.';
$string['step_reto_wait'] = 'It opens in a competency after {$a->practice} practice questions while your mastery stays below {$a->umbral}%.';
$string['step_final_text'] = 'A real exam with questions you have never seen. One attempt.';
$string['step_final_done'] = 'Completed. Review your result and compare it with your diagnostic.';
$string['stepstate_done'] = 'Completed';
$string['stepstate_active'] = 'In progress';
$string['stepstate_open'] = 'Available';
$string['stepstate_progress'] = 'Under way';
$string['stepstate_locked'] = 'Locked';
$string['stepstate_off'] = 'Not available';
$string['stepaction_start'] = 'Start';
$string['stepaction_continue'] = 'Continue';
$string['next_continue'] = 'Continue your {$a}';
$string['next_diag'] = 'Take your diagnostic';
$string['next_final'] = 'Take your final mock exam';
$string['next_reto'] = 'Do your {$a} AI challenge';
$string['next_gym'] = 'Train in the {$a} gym';

// Route rules.
$string['reason_needdiag'] = 'Take the diagnostic first.';
$string['reason_diagdone'] = 'You already took the diagnostic.';
$string['reason_retodisabled'] = 'The AI challenge is not enabled in this mock exam.';
$string['reason_noretos'] = 'You already used your AI challenges for this competency.';
$string['reason_needpractice'] = 'Practise {$a} more questions in this competency to open it.';
$string['reason_masteryhigh'] = 'Your mastery is already above {$a}%: take the final mock exam instead.';
$string['reason_finalpractice'] = 'Practise {$a->left} more questions in {$a->comp}.';
$string['reason_finalreto'] = 'Do your {$a} AI challenge (or raise your mastery above the threshold).';
$string['reason_finaldone'] = 'You already took the final mock exam.';
$string['reason_norealleft'] = 'You already used the available full mock exams.';
$string['invalidmode'] = 'Invalid mock exam mode.';
$string['invalidcompetency'] = 'The competency is not configured in this mock exam.';
$string['examinprogress'] = 'You have an exam in progress: finish it before starting another one.';
$string['devmode'] = 'Development mode';
$string['devmode_desc'] = 'For testing: the route does not block any mode (repeatable diagnostic, unlimited real exams, final and AI challenge always open) and exams may repeat already seen questions. Turn it off before using with students.';
$string['devmode_banner'] = 'Development mode is on: every mode is open. Turn it off in Site administration > Plugins > Activity modules > Simulacro.';
$string['modenotavailable'] = 'You cannot do this yet: {$a}';
$string['bankempty'] = 'The bank has no questions yet for this competency and level. Tell your teacher.';
$string['attemptnotopen'] = 'This attempt no longer accepts answers.';
$string['sectionclosed'] = 'The time for this module is over: the answer was not saved.';

// Teacher dashboard and course page.
$string['teacherhub'] = 'Teacher panel';
$string['teacherhubintro'] = 'Course summary by competency. Open the results panel to see what students fail most, by affirmation and evidence, and each student in detail.';
$string['openresults'] = 'Results panel';
$string['configure'] = 'Configure';
$string['kpidiagdone'] = 'Diagnostics';
$string['kpifinaldone'] = 'Finals';
$string['bycompetency'] = 'By competency';
$string['bycompetencyhelp'] = 'Averages per competency. The gain compares the final with the diagnostic of the same students.';
$string['avgdiag'] = 'Diagnostic';
$string['avgfinal'] = 'Final';
$string['avgmastery'] = 'Mastery';
$string['gain'] = 'Gain';
$string['banklow'] = 'The bank has {$a->banked} questions: the route needs {$a->needed} unique ones per student.';
$string['portadahint'] = 'For the dashboard to take over the course page, the mock exam must be in the General section.';
$string['useasportada'] = 'Use as course page';
$string['portadamoved'] = 'The mock exam is now the course page.';
$string['portadaeditnote'] = 'Mock exam dashboard: it is shown full width when you leave edit mode.';

// Form.
$string['form_exam'] = 'Exam';
$string['form_comps'] = 'Competencies';
$string['form_comps_help'] = 'Tick the competencies of the mock exam. For each one: questions in the real exam (diagnostic, full and final), minutes of its module (0 = no limit), questions in a short quiz and order. Next to it, how many questions the bank has per level.';
$string['form_include'] = 'Include';
$string['form_full'] = 'Questions';
$string['form_minutes'] = 'Minutes';
$string['form_short'] = 'Short';
$string['form_order'] = 'Order';
$string['form_bank'] = 'Bank: {$a}';
$string['form_route'] = 'Student route';
$string['form_ruta'] = 'Full route';
$string['form_ruta_label'] = 'Diagnostic, training, AI challenge and final mock exam';
$string['form_ruta_help'] = 'When enabled, students follow the route: mandatory diagnostic, short quizzes and gym from the bank, AI challenge with a quota and final mock exam. When disabled (older activities), there is only an AI challenge per competency, without limits.';
$string['form_realextra'] = 'Additional full mock exams';
$string['form_realextra_help'] = 'Full timed exams a student can take after the diagnostic (besides the final).';
$string['form_gymsize'] = 'Questions per gym session';
$string['form_gymsize_help'] = 'The gym builds short practice sets from the bank weighted towards the evidences the student fails most, without neglecting the rest.';
$string['form_iaattempts'] = 'AI challenges per competency';
$string['form_iaattempts_help'] = 'How many personalised AI-generated exams each student can request per competency (0 = no challenge). Each challenge uses AI quota.';
$string['form_iasize'] = 'Questions per AI challenge';
$string['form_iasize_help'] = 'Size of the personalised exam.';
$string['form_iaumbral'] = 'Mastery threshold (%)';
$string['form_iaumbral_help'] = 'The AI challenge of a competency opens only while the student mastery is below this percentage. Above it, the final mock exam is suggested.';
$string['form_iaminpractica'] = 'Minimum practice before the challenge';
$string['form_iaminpractica_help'] = 'Practice questions (short quizzes and gym) the student must answer in the competency before its AI challenge opens.';
$string['form_finalenabled'] = 'Final mock exam';
$string['form_finalenabled_label'] = 'Offer the final mock exam (never-seen questions, one attempt)';
$string['form_finalminpractica'] = 'Minimum practice before the final';
$string['form_finalminpractica_help'] = 'Practice questions the student must answer in EACH competency before the final opens. In each competency they must also have used their AI challenge or be above the threshold.';
$string['form_portada'] = 'Course page';
$string['form_portada_label'] = 'Show the dashboard on the course page';
$string['form_portada_help'] = 'The dashboard is rendered as the activity content on the course page. In a Custom sections course it takes the full width; keep the mock exam in the General section.';
$string['form_err_nocomp'] = 'Include at least one competency.';
$string['form_err_range'] = 'Check the numbers: questions between 1 and 200, short between 1 and 100, minutes between 0 and 600.';
$string['form_err_between'] = 'Must be between {$a->min} and {$a->max}.';
$string['form_err_onepercourse'] = 'This course already has a mock exam: configure everything there (one per course).';

// Attempt screen: timed modules.
$string['examanswered'] = 'Answered';
$string['examautosave'] = 'Saved automatically';
$string['statusunanswered'] = 'Not answered';
$string['finishsection'] = 'Finish module';
$string['finishsectionconfirm'] = 'You are about to finish this module. You will not be able to change your answers. Continue?';
$string['finishsectionpending'] = '{n} questions are still unanswered and count as wrong. Finish the module anyway?';
$string['resultbycompetency'] = 'Result by competency';
$string['unansweredcount'] = '{$a} not answered';
$string['pausetitle_start'] = 'Before you start';
$string['pausetitle_next'] = '{$a->done} of {$a->total} modules done';
$string['pausetext'] = 'This exam has one module per competency. Each module has its own time and you can rest between modules.';
$string['modulequestions'] = '{$a} questions';
$string['moduleminutes'] = '{$a} minutes';
$string['moduledone'] = 'Finished';
$string['nextmodule'] = 'Next: {$a}';
$string['moduletimerhelp'] = 'The clock starts when you press Start and does not stop if you close the page.';
$string['modulenofeedback'] = 'You will see the results when the exam is over.';
$string['startmodule'] = 'Start module';
$string['pauselater'] = 'Continue later';

// Competency detail.
$string['backtohub'] = 'Back to the dashboard';
$string['masterybyafirmacion'] = 'Your mastery by affirmation';
$string['masterybyafirmacionhelp'] = 'Each affirmation of the ICFES framework is measured through several evidences. The bars show your current mastery in each one.';
$string['evidenceattempts'] = '{$a->correct} of {$a->attempts}';
$string['yourcommonerrors'] = 'Your most frequent mistakes';
$string['yourcommonerrorshelp'] = 'The faulty reasoning behind the options you choose when you get it wrong.';
$string['noerrorsyetstudent'] = 'No mistakes recorded in this competency yet.';
$string['nohistoryyet'] = 'You have not done anything in this competency yet.';

// Results panel.
$string['reporthubintro'] = 'The whole mock exam in one place: by competency, by affirmation and evidence, by type of mistake and by student.';
$string['tab_resumen'] = 'Summary';
$string['tab_competencias'] = 'Competencies';
$string['tab_estudiantes'] = 'Students';
$string['scope'] = 'Scope';
$string['scope_todos'] = 'Everything';
$string['scope_diagnostico'] = 'Diagnostic only';
$string['scope_final'] = 'Final only';
$string['datacomputed'] = 'Data as of {$a}';
$string['datanotcomputed'] = 'Data not computed yet';
$string['refreshnow'] = 'Refresh now';
$string['aggrefreshed'] = 'Data refreshed.';
$string['heatmap'] = 'Map by affirmation';
$string['heatmaphelp'] = 'Course success rate in each affirmation of each competency: red is where they fail most.';
$string['nomarco'] = 'No affirmations in the framework.';
$string['byafirmacion'] = 'Success by affirmation';
$string['evidencemostfailed'] = 'From the most failed evidence to the best mastered one.';
$string['commonerrorshelpv3'] = 'How many times students chose a distractor of each mistake type (all answers, not only the last one).';
$string['hardestquestions'] = 'Lowest success questions';
$string['hardestquestionshelp'] = 'Bank questions with at least 3 answers, from the most failed.';
$string['viewquestion'] = 'View question';
$string['studentstablehelp'] = 'One student per row: diagnostic and mastery per competency. Sort by any column and download the table.';

// Global report.
$string['globalreport'] = 'Site-wide mock exam report';
$string['globalreporteyebrow'] = 'All courses';
$string['globalreportintro'] = 'Diagnostic versus final by competency in each mock exam course, and the summary by level.';
$string['bylevel'] = 'By level';
$string['bycourse'] = 'By course';
$string['nstudents'] = '{$a} students';
$string['diagtofinalhelp'] = 'Each cell: diagnostic and final average, weighted by students.';
$string['nocoursesyet'] = 'There are no mock exam courses with results yet.';
$string['classicactivity'] = 'classic activity';
$string['bankstatus'] = 'Question bank';
$string['openbank'] = 'Open the bank';
$string['bankpreview'] = 'Bank block #{$a}';
$string['backtobank'] = 'Back to the bank';

// Privacy (v3).
$string['privacy:metadata:saberpro_attempt_section'] = 'The modules of a timed exam and their time.';
$string['privacy:metadata:saberpro_attempt_section:timestarted'] = 'When the student started the module.';
$string['privacy:metadata:saberpro_attempt_section:timefinished'] = 'When the module was closed.';
$string['privacy:metadata:saberpro_user_comp'] = 'Student summary per competency in the mock exam.';
$string['privacy:metadata:saberpro_user_comp:userid'] = 'The student.';
$string['privacy:metadata:saberpro_user_comp:diagpct'] = 'Diagnostic success rate.';
$string['privacy:metadata:saberpro_user_comp:finalpct'] = 'Final mock exam success rate.';
$string['privacy:metadata:saberpro_user_comp:mastery'] = 'Current mastery of the competency.';
$string['privacy:metadata:saberpro_user_comp:lastactivity'] = 'Last activity in the mock exam.';
$string['privacy:metadata:saberpro_skill_profile'] = 'Student mastery per framework evidence (shared across mock exams).';
$string['privacy:metadata:saberpro_skill_profile:userid'] = 'The student.';
$string['privacy:metadata:saberpro_skill_profile:competencytag'] = 'The competency of the evidence.';
$string['privacy:metadata:saberpro_skill_profile:masterylevel'] = 'The estimated mastery (0 to 1).';
$string['privacy:metadata:saberpro_skill_profile:lastdiagnostico'] = 'The type of the last mistake made in the evidence.';
$string['plus_nav_home'] = 'Home';
$string['plus_nav_dashboard'] = 'Dashboard';
$string['plus_nav_report'] = 'Course results';
$string['plus_nav_students'] = 'Students';
$string['plus_nav_bank'] = 'Question bank';
$string['plus_nav_global'] = 'Global report';
$string['plus_nav_settings'] = 'Activity settings';
$string['plus_nav_engine'] = 'RAG engine';
$string['plus_group_simulator'] = 'Simulator';
$string['plus_group_teacher'] = 'Teacher';
$string['plus_group_competencies'] = 'Competencies';
$string['plus_teacherrole'] = 'Teacher';
$string['plus_badge_done'] = 'Done';
$string['plus_pill_mastery'] = '{$a}% mastery';
$string['plus_cta_next'] = 'Next step';
$string['plus_cta_course'] = 'My simulator';
$string['plus_hello'] = 'Hello,';
$string['plus_hello_sub'] = 'Keep preparing for the {$a}';
$string['plus_exam'] = 'Exam';
$string['plus_hero_a'] = 'Get ready for your';
$string['plus_hero_b'] = 'with artificial intelligence';
$string['plus_hero_text_a'] = 'Diagnose, train and pass the test with';
$string['plus_hero_text_b'] = 'exams like the real one';
$string['plus_hero_text_c'] = 'AI-made challenges';
$string['plus_hero_text_d'] = 'and';
$string['plus_hero_text_e'] = 'results by competency';
$string['plus_next_text'] = 'Recommended from your route and your results.';
$string['plus_go'] = 'Start';
$string['plus_route_sub'] = 'Four stages: each one unlocks the next.';
$string['plus_state'] = 'Status';
$string['plus_status'] = 'Stage';
$string['plus_alldone'] = 'Complete';
$string['plus_yourprogress'] = 'Your progress';
$string['plus_progress_title'] = 'You are at {$a}% mastery';
$string['plus_progress_weak'] = 'Reinforce {$a}';
$string['plus_progress_keep'] = 'Keep going: practice all your competencies';
$string['plus_progress_none'] = 'Take your diagnostic';
$string['plus_progress_none_line'] = 'Your mastery appears when you finish it';
$string['plus_keeppracticing'] = 'Keep practicing';
$string['plus_continue_sub'] = 'Your route to the {$a}';
$string['plus_viewcompetencies'] = 'See competencies';
$string['plus_routeprogress'] = 'Route progress';
$string['plus_comp_sub'] = 'Short practice, gym and AI challenge for each competency.';
$string['plus_nomastery'] = 'No mastery yet';
$string['plus_band_support'] = 'Needs support';
$string['plus_band_progress'] = 'In progress';
$string['plus_band_mastery'] = 'Mastered';
$string['plus_band_none'] = 'No data';
$string['plus_academicprogress'] = 'Your academic progress';
$string['plus_journey_a'] = 'Your path to the';
$string['plus_journey_lead'] = 'The university simulator to reach the state exam with a clear plan, guided practice and results you can review.';
$string['plus_feat1_t'] = 'Exams like the real one';
$string['plus_feat1_x'] = 'Diagnostic and final exam with time per module, a booklet per competency and multiple-choice questions.';
$string['plus_feat2_t'] = 'AI training';
$string['plus_feat2_x'] = 'Short practices, gym and AI-made challenges for what you find hardest.';
$string['plus_feat3_t'] = 'Results by competency';
$string['plus_feat3_x'] = 'Your mastery by competency and evidence, so you know exactly what to reinforce.';
$string['plus_teacher_title'] = 'Course results';
$string['plus_openfull'] = 'Open the simulator';
$string['plus_autosave'] = 'Your answers are saved automatically';
$string['plus_nextmodule'] = 'Next module';
$string['plus_aiworking'] = 'AI at work';
$string['plus_train_tag'] = 'AI training';
$string['plus_train_title'] = 'Practice this competency';
$string['plus_train_line'] = 'Short practices, a gym with what you miss most and an AI-made challenge';
$string['plus_brand_level'] = '{$a} simulator';
$string['plus_scene_reto'] = 'AI challenge';
$string['plus_scene_ai'] = 'INCCA AI engine';
$string['plus_scene_ai_sub'] = 'Questions made for you';
$string['plus_scene_route'] = 'Your route: {$a}%';
$string['plus_dock_question'] = 'Question';
$string['plus_dock_of'] = 'of {$a}';
$string['plus_dock_answered'] = 'answered';
$string['plus_dock_legend_done'] = 'Answered';
$string['plus_dock_here'] = 'You are here';
$string['plus_dock_open'] = 'See all questions';
$string['net_offline'] = 'No connection: your answers are kept on this device and sent automatically when the network returns. Do not close this page.';
$string['net_unsaved'] = 'Not saved yet: will be sent when the connection returns';
$string['net_pendingfinish'] = '{n} answers have not reached the server yet because of the connection. The module will close as soon as they are saved.';
