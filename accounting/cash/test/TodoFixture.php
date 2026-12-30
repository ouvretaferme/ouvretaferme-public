<?php
namespace cash;

require_once LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php';

/**
 * La file « À traiter » lue par les tests : ses groupes, l'adresse que chaque ligne ouvre, et la fenêtre jouée par sa page.
 *
 * Un trait, pour les décors SumUp et ceux qui n'ont pas le même parent. Hors d'un `.t.php`, que le lanceur instancierait :
 * chaque fichier qui en fait `use` le charge par `require_once`.
 */
trait TodoFixture {

	use \structure\PageReplayFixture;

	/** Les éléments de la file, groupe par groupe, ceux que « Afficher les autres » garde compris. */
	protected function getTodoElements(array $groups): \Collection {

		$cElement = new \Collection();

		foreach($groups as ['cElement' => $cElementShown, 'cElementMore' => $cElementMore]) {
			$cElement->mergeCollection($cElementShown);
			$cElement->mergeCollection($cElementMore);
		}

		return $cElement;

	}

	/** Les groupes et le nombre de lignes de chacun, dans l'ordre où la file les montre. */
	protected function getTodoCounts(array $groups): array {
		return array_map(fn($group) => $group['count'], $groups);
	}

	/** Les groupes qui portent une transaction, une vente ou un virement donné : un seul s'il a sa ligne, aucun sinon. */
	protected function getTodoGroups(array $groups, \Closure $match): array {
		return array_keys(array_filter($groups, fn($group) => $this->getTodoElements([$group])->contains($match)));
	}

	/** La file rendue à une personne qui peut écrire. En CLI personne n'est connecté : elle se rendrait en lecture seule. */
	protected function renderTodo(Register $eRegister, array $groups, \Collection $cSaleIgnored = new \Collection()): string {

		$this->setAdminOnline();

		return $this->renderTodoOnline($eRegister, $groups, $cSaleIgnored);

	}

	/** La file rendue à la personne en ligne, dont les droits choisissent les fenêtres. */
	protected function renderTodoOnline(Register $eRegister, array $groups, \Collection $cSaleIgnored = new \Collection()): string {

		$eRegister['eImportLast'] = new Import();
		$eRegister['reprise'] = NULL;

		return new TodoUi()->get($eRegister, $groups, $cSaleIgnored);

	}

	/** Les adresses des fenêtres que les lignes ouvrent, une par ligne qui a un geste. */
	protected function getTodoUrls(string $html): array {

		preg_match_all('/<a href="([^"]+)" class="util-link-cover">/', $html, $matches);

		return array_map(html_entity_decode(...), $matches[1]);

	}

	/**
	 * Joue une page par son adresse, comme le clic sur une ligne, et rend son action avec ce qu'elle a posé.
	 *
	 * @return array{0: string, 1: \stdClass}
	 */
	protected function openTodo(string $url): array {

		[$path, $query] = explode('?', ltrim($url, '/'));

		parse_str($query, $input);

		return $this->playTodo($path, $input, 'GET');

	}

	/** @return array{0: string, 1: \stdClass, 2: ?string} la classe de l'action, ce que la page a posé, l'adresse d'une redirection */
	protected function playTodo(string $path, array $input, string $method = 'POST'): array {

		$request = array_map(fn($value) => is_array($value) ? array_map(strval(...), $value) : (string)$value, $input) + ['structure' => (string)static::STRUCTURE];
		$data = new \stdClass();

		$thrown = $this->replayPage($path, NULL, $method, \user\ConnectionLib::getOnline(), $request, data: $data);

		if($thrown instanceof \RedirectAction) {
			return [\RedirectAction::class, $data, new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown)];
		}

		if($thrown instanceof \FailAction) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($thrown);
			return [\FailAction::class.' '.(is_string($fail) ? $fail : $fail->getLast()), $data, NULL];
		}

		return [get_class($thrown).($thrown instanceof \Action ? '' : ' '.$thrown->getMessage()), $data, NULL];

	}

}
?>
