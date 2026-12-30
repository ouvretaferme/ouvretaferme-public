<?php
namespace block;

require_once __DIR__.'/../../../main/learning/test/LearningFixture.t.php';

/**
 * Le « + » pendant qu'un bloc s'écrit (`BlockEditor.insert()`, `insertInNew()`, `place()`) : le bloc en cours
 * s'enregistre, et le bloc demandé s'ouvre à la place où on l'a demandé.
 *
 * `block.js` tourne dans node, chargé tel quel, sur la page d'édition que le produit rend. L'envoi est simulé : il
 * pose dans cette page les instructions que `block/block:doCreate` a rendues pour le même bloc, posté à la même
 * place. Le défilement, la barre du bloc et le curseur, qui demandent un écran, ne font que noter leur appel.
 *
 * Lancement : dev/test package=block file=BlockInsertScript
 */
class BlockInsertScriptTest extends \learning\LearningFixtureTest {

	const OWNER = \learning\BlockOwnerLib::LESSON;

	// Le « + » d'un bloc, et celui de tête du corps d'un conteneur
	const AFTER = '#block-%d > .block-insert > a';
	const HEAD = '[data-block-body="%d"] > .block-insert > a';

	private \learning\Lesson $eLesson;
	private Block $eBlockSection;
	private Block $eBlockInside;
	private Block $eBlockText;

	/**
	 * La liste d'étapes enregistrée n'a pas de « + » dans le contenu : l'étape ou la sous-étape demandée pendant
	 * qu'elle naît passe par le plan. La page ne saute pas, l'auteur ayant déjà la place sous les yeux.
	 */
	public function testStepsOpenWhatWasAsked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([BlockTypeLib::ITEM, BlockTypeLib::SUBSTEP] as $child) {

			foreach(['entre deux blocs', 'en premier bloc de la leçon', 'dans une section vide', 'dans une section, sous un texte', 'en tête d\'une section'] as $place) {

				$case = $child.' '.$place;

				[$first, $posted] = $this->start($place);

				$result = $this->play($first, $posted, BlockTypeLib::STEPS, $child);

				if($result === []) {
					continue;
				}

				$eBlockSteps = $this->getLast(BlockTypeLib::STEPS);
				$eBlockItem = $this->getLast(BlockTypeLib::ITEM);

				$this->assertEquals($posted, $result['posted'], $case.' : prémisse, la réponse jouée est celle de la place où le script enregistre les étapes');
				$this->assertEquals(1, $result['saves'], $case.' : les étapes s\'enregistrent une fois');
				$this->assertEquals([
					'type' => $child,
					'parents' => array_map(fn(Block $e) => (string)$e['id'], str_contains($place, 'section') ? [$this->eBlockSection, $eBlockSteps] : [$eBlockSteps]),
					// Une sous-étape naît en tête des siennes, sous l'étape ; une étape, après elle.
					'step' => ($child === BlockTypeLib::SUBSTEP) ? (string)$eBlockItem['id'] : NULL,
					'after' => ($child === BlockTypeLib::ITEM) ? (string)$eBlockItem['id'] : NULL,
				], $result['open'], $case.' : le bloc demandé est ouvert dans la liste qui vient de naître');
				$this->assertEquals(0, $result['jumps'], $case.' : la page ne saute pas');

			}

		}

	}

	/**
	 * Le bloc du dessus supprimé pendant que les étapes s'enregistrent : elles se retrouvent par celui du dessous.
	 */
	public function testStepsFoundWithoutTheBlockAbove(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$first, $posted] = $this->start('entre deux blocs');

		$result = $this->play($first, $posted, BlockTypeLib::STEPS, BlockTypeLib::SUBSTEP, ['removed' => TRUE]);

		if($result !== []) {
			$this->assertEquals([(string)$this->getLast(BlockTypeLib::STEPS)['id']], $result['open']['parents'] ?? NULL, 'la sous-étape s\'ouvre dans les étapes qui viennent de naître');
		}

	}

	/**
	 * Les réponses et les chiffres enregistrés gardent leur « + » dans le contenu, qui reprend le geste.
	 */
	public function testAnswersAndFiguresOpenWhatWasAsked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach([BlockTypeLib::ANSWERS => BlockTypeLib::ANSWER, BlockTypeLib::FIGURE => BlockTypeLib::ITEM] as $parent => $child) {

			foreach(['entre deux blocs', 'dans une section, sous un texte'] as $place) {

				$case = $parent.' '.$place;

				[$first, $posted] = $this->start($place);

				$result = $this->play($first, $posted, $parent, $child);

				if($result === []) {
					continue;
				}

				$this->assertEquals($child, $result['open']['type'] ?? NULL, $case.' : le bloc demandé est ouvert');
				$this->assertEquals((string)$this->getLast($child)['id'], $result['open']['after'] ?? NULL, $case.' : après le premier');
				$this->assertEquals((string)$this->getLast($parent)['id'], array_last($result['open']['parents'] ?? []), $case.' : dans le parent qui vient de naître');

			}

		}

	}

	/**
	 * Sans rien d'écrit, il n'y a rien à enregistrer. Refusé, le bloc reste ouvert avec son erreur, et la suite
	 * demandée est abandonnée.
	 */
	public function testNothingOpensWithoutASavedParent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$first, $posted] = $this->start('entre deux blocs');

		$expected = ['type' => BlockTypeLib::STEPS, 'parents' => [], 'step' => NULL, 'after' => (string)$this->eBlockText['id']];

		$result = $this->play($first, $posted, BlockTypeLib::STEPS, BlockTypeLib::SUBSTEP, ['written' => FALSE]);

		if($result !== []) {
			$this->assertEquals(0, $result['saves'], 'rien d\'écrit : rien ne s\'enregistre');
			$this->assertEquals($expected, $result['open'], 'rien d\'écrit : les étapes restent le bloc à écrire');
			$this->assertEquals(2, $result['focus'], 'rien d\'écrit : le curseur, posé à l\'ouverture, revient au premier champ');
		}

		$result = $this->play($first, $posted, BlockTypeLib::STEPS, BlockTypeLib::SUBSTEP, ['accepted' => FALSE]);

		if($result !== []) {
			$this->assertEquals(1, $result['saves'], 'refusé : l\'envoi part une fois, sans se rejouer');
			$this->assertEquals($expected, $result['open'], 'refusé : les étapes restent le bloc à écrire');
		}

	}

	/**
	 * Le « + » sous un bloc à écrire vient de celui qu'on a choisi au menu, encore ouvert à ce moment : il est refermé,
	 * et ne propose que ce que sa place admet. Le bloc qu'il pose s'ouvre sous celui qui vient de s'enregistrer.
	 */
	public function testInsertUnderABlockBeingWritten(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		foreach(['entre deux blocs' => 'eBlockText', 'dans une section, sous un texte' => 'eBlockInside', 'en tête d\'une section' => 'eBlockInside'] as $place => $neighbour) {

			[$first, $posted] = $this->start($place);

			$result = $this->play($first, $posted, BlockTypeLib::TEXT, BlockTypeLib::QUOTE, ['below' => TRUE]);

			if($result === []) {
				continue;
			}

			$inSection = ($neighbour === 'eBlockInside');
			$choices = $result['below']['choices'] ?? [];

			$this->assertEquals(['opened' => FALSE, 'list' => TRUE], array_diff_key($result['below'] ?? [], ['choices' => NULL]), $place.' : le « + » est refermé, avec sa liste');
			$this->assertTrue(in_array(BlockTypeLib::QUOTE, $choices), $place.' : il propose une citation');
			$this->assertEquals($inSection, in_array(BlockTypeLib::SUBSECTION, $choices), $place.' : la Sous-section ne se propose que dans une Section');
			$this->assertEquals($inSection === FALSE, in_array(BlockTypeLib::SECTION, $choices), $place.' : la Section ne se propose qu\'au premier niveau');

			$this->assertEquals([
				'type' => BlockTypeLib::QUOTE,
				'parents' => $inSection ? [(string)$this->eBlockSection['id']] : [],
				'step' => NULL,
				'after' => (string)$this->getLast(BlockTypeLib::TEXT)['id'],
			], $result['open'], $place.' : la citation s\'ouvre sous le texte qui vient de naître');

		}

	}

	/**
	 * Une Sous-section enregistrée n'a pas de « + » après elle (`BlockUi::getContainer()`), et celle qui s'écrit non plus :
	 * le bloc demandé n'aurait pas de place où s'ouvrir. Une seconde s'ajoute à la suite de la première depuis le plan,
	 * et la page saute alors au bloc posé.
	 */
	public function testSubsectionHasNoInsertAfterIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$first] = $this->start('dans une section, sous un texte');

		$result = $this->run(['page' => $this->getPage(), 'first' => $first, 'type' => BlockTypeLib::SUBSECTION]);

		if($result !== []) {
			$this->assertEquals(BlockTypeLib::SUBSECTION, $result['open']['type'] ?? NULL, 'depuis le menu, la Sous-section s\'ouvre');
			$this->assertEquals(NULL, $result['below'], 'sans « + » sous elle');
		}

		$eBlockSubsection = $this->create(BlockTypeLib::SUBSECTION, ['after' => (string)$this->eBlockInside['id']], 'Sous-partie');

		$result = $this->run([
			'page' => $this->getPage(),
			'at' => '#block-plan-'.$eBlockSubsection['id'].' [data-block-insert-at="'.BlockTypeLib::SUBSECTION.'"]',
		]);

		if($result !== []) {

			$this->assertEquals([
				'type' => BlockTypeLib::SUBSECTION,
				'parents' => [(string)$this->eBlockSection['id']],
				'step' => NULL,
				'after' => (string)$eBlockSubsection['id'],
			], $result['open'], 'depuis le plan, la seconde s\'ouvre après la première');
			$this->assertEquals(NULL, $result['below'], 'sans « + » non plus');
			$this->assertEquals(1, $result['jumps'], 'et la page saute à elle');

		}

	}

	/**
	 * Une leçon neuve : des étapes, un texte, une section qui porte un texte, un dernier texte, sauf pour la place qui
	 * demande une leçon ou une section vide. Rend le « + » de la place demandée, et ce que le script poste pour un bloc qui y naît.
	 *
	 * @return array{0: string|null, 1: array<string, string>}
	 */
	private function start(string $place): array {

		$this->actAs($this->eUserAdmin);

		$eCourse = $this->createCourse($this->getCommunity(self::COMMUNITY_EDUCATION), \learning\Course::DRAFT, \learning\Course::PRIVATE);

		$this->eLesson = $this->createLesson($this->createChapter($eCourse, 'Module'), 'Leçon à blocs', 10);

		if($place === 'en premier bloc de la leçon') {
			return [NULL, []];
		}

		// Des étapes déjà là : le geste ne doit pas se reprendre chez elles.
		$eBlockSteps = $this->create(BlockTypeLib::STEPS, [], 'Déjà là');

		$this->eBlockText = $this->create(BlockTypeLib::TEXT, ['after' => (string)$eBlockSteps['id']], 'Avant');
		$this->eBlockSection = $this->create(BlockTypeLib::SECTION, ['after' => (string)$this->eBlockText['id']], 'Partie');
		$this->create(BlockTypeLib::TEXT, ['after' => (string)$this->eBlockSection['id']], 'Après');

		if($place === 'dans une section vide') {
			return [sprintf(self::HEAD, $this->eBlockSection['id']), ['parent' => (string)$this->eBlockSection['id']]];
		}

		$this->eBlockInside = $this->create(BlockTypeLib::TEXT, ['parent' => (string)$this->eBlockSection['id']], 'Dedans');

		return match($place) {
			'entre deux blocs' => [sprintf(self::AFTER, $this->eBlockText['id']), ['after' => (string)$this->eBlockText['id']]],
			'dans une section, sous un texte' => [sprintf(self::AFTER, $this->eBlockInside['id']), ['after' => (string)$this->eBlockInside['id']]],
			'en tête d\'une section' => [sprintf(self::HEAD, $this->eBlockSection['id']), ['before' => (string)$this->eBlockInside['id']]],
		};

	}

	/**
	 * Écrit un bloc `$type` posé par le « + » `$first`, puis demande `$next` par le « + » de ce bloc à écrire, ou par
	 * celui qui est sous lui (`below`). `written` à FALSE n'y écrit rien, `accepted` à FALSE refuse l'envoi, et `removed`
	 * supprime le bloc du dessus pendant l'envoi.
	 */
	private function play(?string $first, array $posted, string $type, string $next, array $options = []): array {

		$page = $this->getPage();

		$this->create($type, $posted, 'Premier', $instructions);

		return $this->run([
			'page' => $page,
			'first' => $first,
			'type' => $type,
			'next' => $next,
			'instructions' => $instructions,
		] + $options + ['written' => TRUE, 'accepted' => TRUE, 'below' => FALSE, 'removed' => FALSE]);

	}

	/** Un bloc créé par la route que le script poste, et les instructions de sa réponse, par sélecteur. */
	private function create(string $type, array $posted, string $title, ?array &$instructions = NULL): Block {

		$data = $this->executeView('block/block:doCreate', $posted + [
			'owner' => self::OWNER,
			'reference' => (string)$this->eLesson['id'],
			'draft' => '1',
			'type' => $type,
			'variant' => BlockTypeLib::getVariants($type)[0] ?? '',
			'title' => $title,
			'content' => '<p>'.$title.'</p>',
			// Le surtitre d'une section, que son formulaire poste même vide
			'settings' => ['kicker' => ''],
		], 'POST');

		if($this->assertTrue($data instanceof \stdClass, $type.' se crée, lu : '.(is_string($data) ? $data : 'une vue')) === FALSE) {
			throw new \Exception('décor refusé');
		}

		require_once __DIR__.'/../view/block.v.php';

		$view = new \ReflectionProperty(\View::class, 'views')->getValue()['doCreate'];
		$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($view, $data, NULL);

		$instructions = [];

		foreach($output['__instructions'] as [, $selector, $calls]) {
			foreach($calls as $call) {
				$instructions[] = [$selector, $call[0], isset($call[1]) ? $this->getTree($call[1][0]) : []];
			}
		}

		return BlockLib::getById($data->e['id']);

	}

	/** Le bloc de ce type créé le dernier dans la leçon. */
	private function getLast(string $type): Block {

		return Block::model()
			->select(Block::getSelection())
			->whereOwner(self::OWNER)
			->whereReference($this->eLesson['id'])
			->whereType($type)
			->sort(['id' => SORT_DESC])
			->get();

	}

	private function getPage(): array {

		$data = $this->executeView('formation/lecon/'.$this->eLesson['id'].'/edition', []);

		return $this->getTree(new \learning\LessonUi()->getEdition($data->eLesson));

	}

	/**
	 * Les éléments d'un HTML, en `[balise, attributs, enfants]`. Le contenu d'un `<template>` ne se lit pas par l'API du
	 * document : il y entre sous un autre nom, que le script rend à `template`.
	 */
	private function getTree(string $html): array {

		$html = str_replace(['<template', '</template>'], ['<x-template', '</x-template>'], $html);
		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);

		return $this->getNodes($document->body);

	}

	private function getNodes(\Dom\Element $element): array {

		$nodes = [];

		foreach($element->children as $child) {

			$attributes = [];

			foreach($child->attributes as $attribute) {
				$attributes[$attribute->name] = $attribute->value;
			}

			$nodes[] = [strtoupper(str_replace('x-template', 'template', $child->localName)), (object)$attributes, $this->getNodes($child)];

		}

		return $nodes;

	}

	private function run(array $case): array {

		$source = file_get_contents(LIME_DIRECTORY.'/base/block/static/js/block.js');

		return \scene\NodeTest::run($this, strtr(self::SCRIPT, [
			'__SOURCE__' => json_encode($source),
			'__CASE__' => json_encode($case),
		]), 'ce test éprouve le « + » de l\'éditeur de blocs');

	}

	private const SCRIPT = <<<'JS'
const test = __CASE__;

// Les sélecteurs que block.js emploie : balise, id, classe, attribut, `:scope`, `:not()`, `:is()`, `:last-child`, `:first-child`,
// par `>` ou par descendance.
const part = /^(?:[\w-]+|\*|#[\w-]+|\.[\w-]+|\[[\w-]+(?:="[^"]*")?\]|:[\w-]+(?:\((?:[^()]|\([^()]*\))*\))?)/;

const split = selector => {

	const list = [''];
	let depth = 0;

	for(const character of selector) {

		depth += (character === '(') - (character === ')');

		if(character === ',' && depth === 0) {
			list.push('');
		} else {
			list[list.length - 1] += character;
		}

	}

	return list.map(item => item.trim());

};

const parse = selector => {

	const steps = [{combinator: null, parts: []}];

	while(selector !== '') {

		const combinator = selector.match(/^\s*>\s*|^\s+/);

		if(combinator !== null) {
			steps.push({combinator: combinator[0].trim(), parts: []});
			selector = selector.substring(combinator[0].length);
			continue;
		}

		const found = selector.match(part);

		if(found === null) {
			throw new Error('Sélecteur inconnu : '+ selector);
		}

		steps.at(-1).parts.push(found[0]);
		selector = selector.substring(found[0].length);

	}

	return steps;

};

const matchPart = (element, text, scope) => {

	if(text === '*') {
		return true;
	} else if(text.startsWith('#')) {
		return element.id === text.substring(1);
	} else if(text.startsWith('.')) {
		return element.classList.contains(text.substring(1));
	} else if(text.startsWith('[')) {
		const [name, value] = text.slice(1, -1).split(/=(.*)/s);
		return element.attributes[name] !== undefined && (value === undefined || element.attributes[name] === value.slice(1, -1));
	} else if(text === ':scope') {
		return element === scope;
	} else if(text === ':last-child') {
		return element.nextElementSibling === null;
	} else if(text === ':first-child') {
		return element.previousElementSibling === null;
	} else if(text.startsWith(':not(')) {
		return matches(element, text.slice(5, -1), scope) === false;
	} else if(text.startsWith(':is(')) {
		return matches(element, text.slice(4, -1), scope);
	} else if(text.startsWith(':')) {
		throw new Error('Sélecteur inconnu : '+ text);
	}

	return element.tagName === text.toUpperCase();

};

const matchSteps = (element, steps, scope) => {

	const last = steps.at(-1);

	if(last.parts.every(text => matchPart(element, text, scope)) === false) {
		return false;
	}

	if(steps.length === 1) {
		return true;
	}

	for(let node = element.parentElement; node !== null; node = node.parentElement) {

		if(matchSteps(node, steps.slice(0, -1), scope)) {
			return true;
		}

		if(last.combinator === '>') {
			return false;
		}

	}

	return false;

};

const matches = (element, selector, scope) => split(selector).some(item => matchSteps(element, parse(item), scope));

const toAttribute = name => 'data-'+ name.replace(/[A-Z]/g, letter => '-'+ letter.toLowerCase());
const toName = attribute => attribute.substring(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());

class Element {

	constructor(tagName, attributes = {}, children = []) {

		this.tagName = tagName;
		this.attributes = {...attributes};
		this.children = [];
		this.parentElement = null;

		// Le contenu d'un `<template>` n'est pas dans la page.
		this.content = (tagName === 'TEMPLATE') ? new Element('FRAGMENT') : null;

		(this.content ?? this).append(...children);

		this.dataset = new Proxy({}, {
			get: (_, name) => this.attributes[toAttribute(name)],
			set: (_, name, value) => { this.attributes[toAttribute(name)] = String(value); return true; },
			deleteProperty: (_, name) => delete this.attributes[toAttribute(name)],
			ownKeys: () => Object.keys(this.attributes).filter(name => name.startsWith('data-')).map(toName),
			getOwnPropertyDescriptor: (_, name) => ({value: this.attributes[toAttribute(name)], enumerable: true, configurable: true, writable: true})
		});

		this.classList = {
			contains: name => this.className.split(/\s+/).includes(name),
			add: name => { this.classList.contains(name) || (this.className += ' '+ name); },
			remove: name => { this.className = this.className.split(/\s+/).filter(item => item !== name).join(' '); }
		};

	}

	static build([tagName, attributes, children]) {
		return new Element(tagName, attributes, children.map(Element.build));
	}

	get id() { return this.attributes.id ?? ''; }
	get className() { return this.attributes.class ?? ''; }
	set className(value) { this.attributes.class = value; }
	get value() { return this.attributes.value ?? ''; }
	get inert() { return this.attributes.inert !== undefined; }
	set inert(value) { value ? this.attributes.inert = '' : delete this.attributes.inert; }

	get childElementCount() { return this.children.length; }
	get firstElementChild() { return this.children[0] ?? null; }
	get lastElementChild() { return this.children.at(-1) ?? null; }
	get previousElementSibling() { return this.parentElement?.children[this.parentElement.children.indexOf(this) - 1] ?? null; }
	get nextElementSibling() { return this.parentElement?.children[this.parentElement.children.indexOf(this) + 1] ?? null; }
	get isConnected() { return body.contains(this); }

	contains(node) {
		return node === this || (node?.parentElement !== null && node?.parentElement !== undefined && this.contains(node.parentElement));
	}

	closest(selector) {
		return this.matches(selector) ? this : (this.parentElement?.closest(selector) ?? null);
	}

	matches(selector) {
		return matches(this, selector, this);
	}

	querySelectorAll(selector) {

		const found = [];
		const search = node => node.children.forEach(child => {
			matches(child, selector, this) && found.push(child);
			search(child);
		});

		search(this);

		return found;

	}

	qs(selector, each) {

		const found = this.querySelectorAll(selector)[0] ?? null;

		if(found !== null) {
			each?.(found);
		}

		return found;

	}

	qsa(selector, each) {

		const found = this.querySelectorAll(selector);

		if(each !== undefined) {
			found.forEach(each);
		}

		return found;

	}

	remove() {

		if(this.parentElement !== null) {
			this.parentElement.children.splice(this.parentElement.children.indexOf(this), 1);
			this.parentElement = null;
		}

	}

	insertAt(index, nodes) {

		for(const node of nodes) {
			node.remove();
			node.parentElement = this;
			this.children.splice(index++, 0, node);
		}

	}

	append(...nodes) { this.insertAt(this.children.length, nodes); }
	prepend(...nodes) { this.insertAt(0, nodes); }
	after(...nodes) { this.parentElement.insertAt(this.parentElement.children.indexOf(this) + 1, nodes); }

	replaceChildren(...nodes) {
		[...this.children].forEach(child => child.remove());
		this.append(...nodes);
	}

	cloneNode() {
		return new Element(this.tagName, this.attributes, (this.content ?? this).children.map(child => child.cloneNode()));
	}

	// Le HTML d'un élément est ici sa copie, que `innerHTML` et `renderAdjacentHTML()` posent telle quelle.
	get outerHTML() { return this.cloneNode(); }
	get innerHTML() { return (this.content ?? this).children.map(child => child.cloneNode()); }
	set innerHTML(nodes) { this.replaceChildren(...nodes); }

	renderAdjacentHTML(position, node) {

		if(position === 'afterend') {
			this.after(node);
		} else if(position === 'afterbegin') {
			this.prepend(node);
		} else if(position === 'beforeend') {
			this.append(node);
		} else {
			throw new Error('Place inconnue : '+ position);
		}

	}

	hide() { this.classList.add('hide'); }
	removeHide() { this.classList.remove('hide'); }

}

const body = new Element('BODY', {}, test.page.map(Element.build));
const listen = () => {};

const window = {addEventListener: listen};
const document = {
	body: body,
	activeElement: body,
	addEventListener: listen,
	delegateEventListener: listen,
	createElement: name => new Element(name.toUpperCase())
};

const qs = (selector, each) => body.qs(selector, each);
const qsa = (selector, each) => body.qsa(selector, each);

const output = {saves: 0, jumps: 0, focus: 0, posted: null, open: null, below: null};

eval(__SOURCE__ + '\nglobalThis.BlockEditor = BlockEditor;');

// Ce qui demande un écran, ou la saisie d'un champ.
BlockEditor.unselect = BlockEditor.selectPlan = BlockEditor.fillBand = BlockEditor.clearBand = BlockEditor.bringIntoView = listen;
BlockEditor.hold = () => output.jumps++;
BlockEditor.getFirstField = () => ({focus: () => output.focus++});
BlockEditor.isDraftEmpty = () => (test.written === false);

const pose = ([selector, method, tree]) => {

	const node = qs(selector);

	if(node === null) {
		return;
	}

	if(method === 'outerHtml') {
		node.after(...tree.map(Element.build));
		node.remove();
	} else if(method === 'innerHtml') {
		node.replaceChildren(...tree.map(Element.build));
	} else if(method === 'hide') {
		node.hide();
	} else {
		throw new Error('Instruction inconnue : '+ method);
	}

};

// L'envoi du bloc à écrire : la place qu'il poste, puis la réponse du serveur.
BlockEditor.save = () => {

	const writable = qs('#block-new');
	const form = writable.qs('.block-form');

	const previous = BlockEditor.getPreviousId(writable);
	const next = BlockEditor.getBlockId(writable.nextElementSibling);

	output.saves++;

	if(output.saves > 3) {
		throw new Error('L\'envoi se rejoue sans fin');
	}

	if(previous !== null) {
		output.posted = {after: previous};
	} else if(next !== null) {
		output.posted = {before: next};
	} else if(writable.parentElement.dataset.blockBody !== undefined) {
		output.posted = {parent: writable.parentElement.dataset.blockBody};
	} else {
		output.posted = {};
	}

	form.inert = true;

	BlockEditor.saving = Promise.resolve().then(() => {

		BlockEditor.saving = null;

		if(test.removed) {
			writable.previousElementSibling.remove();
		}

		if(test.accepted) {
			test.instructions.forEach(pose);
		} else {
			form.inert = false;
		}

		return test.accepted;

	});

	return BlockEditor.saving;

};

// Le menu d'un « + » ouvert (`Lime.Dropdown.open()`) : le « + » le note, et sa liste quitte la page pour `body`.
const choose = (button, key) => {

	if(button.dataset.dropdown !== undefined) {
		button.dataset.dropdownDisplay = 'around';
		body.append(button.parentElement.qs('.dropdown-list'));
	}

	BlockEditor.insert(button, key);

};

const describe = writable => {

	const parents = [];

	for(let node = writable.parentElement.closest('[data-block]'); node !== null; node = node.parentElement.closest('[data-block]')) {
		parents.unshift(node.dataset.block);
	}

	return {
		type: writable.qs('input[name="type"]').value,
		parents: parents,
		step: writable.parentElement.closest('.util-procedure-step')?.qs('[data-block]').dataset.block ?? null,
		after: BlockEditor.getBlockId(writable.previousElementSibling)
	};

};

const describeBelow = insert => (insert === null) ? null : {
	opened: insert.qs('a').dataset.dropdownDisplay !== undefined,
	list: insert.qs('.dropdown-list') !== null,
	choices: insert.dataset.blockChoices.split(' ')
};

(async () => {

	if(test.at !== undefined) {
		BlockEditor.insertAt(qs(test.at));
		output.below = describeBelow(qs('#block-new > .block-insert'));
	} else {

		if(test.first === null) {
			BlockEditor.start(test.type);
		} else {
			choose(qs(test.first), test.type);
		}

		output.below = describeBelow(qs('#block-new > .block-insert'));

		if(test.written) {
			qs('#block-new .block-form').dataset.blockDirty = '1';
		}

		if(test.next !== undefined) {
			choose(qs(test.below ? '#block-new > .block-insert > a' : '#block-new [data-block-child][data-type="'+ test.next +'"]'), test.next);
			await new Promise(resolve => setTimeout(resolve));
		}

	}

	const writables = qsa('#block-new');

	if(writables.length > 1) {
		throw new Error(writables.length +' blocs à écrire à la fois');
	}

	output.open = (writables.length === 0) ? null : describe(writables[0]);

	process.stdout.write(JSON.stringify(output));

})();
JS;

}
?>
