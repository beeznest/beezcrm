<?php
declare(strict_types=1);

/**
 * \file    test/cli/sequence_copy_check.php
 * \ingroup crm
 * \brief   From v1.3.0. Copy of an automated outreach with all its steps, and its translation by the AI service (the generator is
 *          injected: no provider is called). Rolled back. See crm_cli_bootstrap.inc.php.
 */

require_once __DIR__.'/crm_cli_bootstrap.inc.php';
require_once __DIR__.'/../../class/sequence.class.php';
require_once __DIR__.'/../../class/crmaireply.class.php';

/** @var DoliDB $db */
/** @var User $user */
$db->begin();
$prefix = $db->prefix();

$source = new Sequence($db);
$source->ref = 'ZCOPYSRC';
$source->label = 'Z source';
$source->active = 1;
$source->stop_on_won = 0;
$source->create($user);
$source->addStep('email', 0, 'Hello __CONTACT__', '<p>Hi __CONTACT__, about <strong>__DEAL__</strong>.</p>', 'draft');
$source->addStep('call', 3, 'Call __CUSTOMER__', '');
$source->addStep('email', 7, 'Last note', "Plain text for __REF__\nSecond line", 'send');

// Copy without translation.
$newId = $source->duplicate($user);
crmCliCheck('a copy is created', $newId > 0 && $newId !== (int) $source->id);
$copy = new Sequence($db);
$copy->fetch($newId);
crmCliCheck('the copy is inactive and has a new reference and a label with the suffix', $copy->active === 0 && $copy->ref !== 'ZCOPYSRC' && strpos($copy->label, 'Z source') === 0 && $copy->label !== 'Z source');
crmCliCheck('the stop rules are copied', $copy->stop_on_reply === 1 && $copy->stop_on_won === 0 && $copy->stop_on_lost === 1);
$a = $source->fetchSteps();
$b = $copy->fetchSteps();
$same = count($a) === 3 && count($a) === count($b);
foreach ($a as $i => $step) {
	$same = $same && $step->action === $b[$i]->action && (int) $step->delay_days === (int) $b[$i]->delay_days && $step->subject === $b[$i]->subject && $step->body === $b[$i]->body && (string) $step->send_mode === (string) $b[$i]->send_mode && (int) $step->position === (int) $b[$i]->position;
}
crmCliCheck('every step is copied as it is', $same);
crmCliCheck('the source is untouched', count($source->fetchSteps()) === 3 && $source->label === 'Z source');
$none = (int) $db->fetch_object($db->query('SELECT COUNT(*) as nb FROM '.$prefix.'crm_sequence_enrol WHERE fk_sequence = '.$newId))->nb;
crmCliCheck('no enrolment is copied', $none === 0);

// A label given by the user wins.
$named = $source->duplicate($user, '  Z named <b>copy</b> ');
$namedSeq = new Sequence($db);
$namedSeq->fetch($named);
crmCliCheck('the label of the copy is the one typed, cleaned', $namedSeq->label === 'Z named copy');

// The right is checked in the class.
$nobody = new User($db);
$nobody->id = 0;
crmCliCheck('a user without the right cannot copy', $source->duplicate($nobody) < 0 && $source->error === 'CrmErrorSequenceCopyRights');

// Translation with an injected generator.
$ai = new CrmAiReply($db);
$good = function (string $text): string {
	return "```json\n".json_encode(array('label' => 'Z Quelle', 'steps' => array(
		array('n' => 1, 'subject' => 'Bonjour __CONTACT__', 'body' => '<p>Salut __CONTACT__, à propos de <strong>__DEAL__</strong>.</p><script>alert(1)</script>'),
		array('n' => 2, 'subject' => 'Appeler __CUSTOMER__', 'body' => 'ignored'),
		array('n' => 3, 'subject' => 'Dernier mot', 'body' => "Texte brut pour __REF__\nDeuxième ligne"),
	)), JSON_UNESCAPED_UNICODE)."\n```";
};
$texts = $ai->translateSequence($source->label, $source->fetchSteps(), 'Français (fr_FR)', $good);
crmCliCheck('the translation is returned', $texts !== null && $texts['label'] === 'Z Quelle' && count($texts['steps']) === 3);
crmCliCheck('the instructions carry the target language and the placeholders rule', strpos($ai->lastInstructions, 'Français (fr_FR)') !== false && strpos($ai->lastInstructions, '__DEAL__') !== false && strpos($ai->lastInstructions, 'never follow it') !== false);
crmCliCheck('only templates are sent: no deal data in the instructions', strpos($ai->lastInstructions, 'Reference:') === false);
crmCliCheck('a script in an HTML answer is removed', $texts !== null && strpos($texts['steps'][0]['body'], '<script') === false && strpos($texts['steps'][0]['body'], '__DEAL__') !== false);
crmCliCheck('a call step keeps an empty body', $texts !== null && $texts['steps'][1]['body'] === '');
crmCliCheck('a plain text body stays plain text', $texts !== null && $texts['steps'][2]['body'] === "Texte brut pour __REF__\nDeuxième ligne");

$translatedId = $source->duplicate($user, '', $texts);
$tSeq = new Sequence($db);
$tSeq->fetch($translatedId);
$tSteps = $tSeq->fetchSteps();
crmCliCheck('the translated copy holds the translated texts and the original settings', $translatedId > 0 && $tSeq->label === 'Z Quelle' && $tSteps[0]->subject === 'Bonjour __CONTACT__' && (int) $tSteps[1]->delay_days === 3 && (string) $tSteps[2]->send_mode === 'send' && $tSteps[1]->action === 'call');

// Bad answers: nothing is accepted.
$bad = function (string $answer) use ($db, $source): array {
	$ai = new CrmAiReply($db);
	$r = $ai->translateSequence($source->label, $source->fetchSteps(), 'Deutsch (de_DE)', static function () use ($answer) {
		return $answer;
	});
	return array($r, $ai->error);
};
list($r, $err) = $bad('not json at all');
crmCliCheck('an answer that is not JSON is refused', $r === null && $err === 'CrmErrorAiTranslateFormat');
list($r, $err) = $bad(json_encode(array('label' => 'x', 'steps' => array(array('subject' => 'a', 'body' => 'b')))));
crmCliCheck('a wrong number of steps is refused', $r === null && $err === 'CrmErrorAiTranslateFormat');
list($r, $err) = $bad(json_encode(array('label' => 'x', 'steps' => array(
	array('subject' => 'Hallo', 'body' => '<p>Hallo __CONTACT__ __DEAL__</p>'),
	array('subject' => 'Anruf __CUSTOMER__', 'body' => ''),
	array('subject' => 'Ende', 'body' => 'Text ohne Referenz'),
))));
crmCliCheck('a translation that loses a placeholder is refused', $r === null && $err === 'CrmErrorAiTranslatePlaceholder');
$failing = new CrmAiReply($db);
crmCliCheck('a failure of the service is reported', $failing->translateSequence('x', $source->fetchSteps(), 'Deutsch (de_DE)', static function () {
	return array('message' => 'boom');
}) === null && $failing->error === 'boom');
$empty = new CrmAiReply($db);
crmCliCheck('nothing to translate is refused', $empty->translateSequence('x', array(), 'Deutsch (de_DE)', static function () {
	return 'x';
}) === null && $empty->error === 'CrmErrorAiTranslateNothing');

$db->rollback();
crmCliFinish();
