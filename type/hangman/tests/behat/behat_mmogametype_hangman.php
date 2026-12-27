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
 * Browser navigation for Hangman acceptance tests.
 *
 * @package mmogametype_hangman
 * @category test
 * @copyright 2026 Vasilis Daloukas
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Behat may load the context before Moodle config.php.
require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

/**
 * Open the actual player gate without requiring a second browser window.
 */
class behat_mmogametype_hangman extends behat_base {
    /**
     * Navigate to the enabled fixture through the same gate as the teacher's play link.
     *
     * @When /^I open the Hangman player gate for "([^"]*)"$/
     * @param string $name Unique fixture activity name.
     */
    public function open_player_gate(string $name): void {
        global $DB;
        $game = $DB->get_record('mmogame', ['name' => $name, 'type' => 'hangman'], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('mmogame', $game->id, $game->course, false, MUST_EXIST);
        $url = new moodle_url('/mod/mmogame/gate.php', ['id' => $cm->id, 'pin' => $game->pin]);
        $this->getSession()->visit($url->out(false));
    }

    /**
     * Scroll the game's fixed, internally scrollable root before a native WebDriver click.
     *
     * @When /^I press the Hangman play button$/
     */
    public function press_hangman_play_button(): void {
        $selector = '#olg-hangman .hm-setup > button.hm-primary';
        $query = 'document.querySelector(' . json_encode($selector) . ')';
        $session = $this->getSession();
        $session->wait(30000, $query . ' !== null');
        if (!$session->evaluateScript($query . ' !== null')) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'The Hangman play button was not rendered.',
                $session->getDriver()
            );
        }
        $session->executeScript($query . ".scrollIntoView({block: 'center', inline: 'nearest', behavior: 'instant'})");
        $condition = '(() => { const b = ' . $query . '; if (!b || b.disabled) { return false; } ' .
            'const r = b.getBoundingClientRect(); const hit = document.elementFromPoint(' .
            'r.left + r.width / 2, r.top + r.height / 2); return b.contains(hit); })()';
        $session->wait(10000, $condition);
        $button = $session->getPage()->find('css', $selector);
        if (!$button || !$session->evaluateScript($condition)) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'The Hangman play button is not hit-testable after scrolling.',
                $session->getDriver()
            );
        }
        $button->click();
    }

    /**
     * Wait for a playable board, or report its visible error or waiting state.
     *
     * @Then /^a playable Hangman word should appear$/
     */
    public function playable_word_should_appear(): void {
        $condition = "document.querySelector('.hm-clue') !== null || " .
            "Array.from(document.querySelectorAll('.hm-board .hm-message')).some(" .
            "node => node.textContent.trim() !== '…' && node.textContent.trim() !== '')";
        $this->getSession()->wait(30000, $condition);
        $page = $this->getSession()->getPage();
        if (!$page->find('css', '.hm-clue')) {
            $message = $page->find('css', '#olg-hangman .hm-message');
            $root = $page->find('css', '#olg-hangman');
            $html = $page->find('css', 'html');
            $screen = $html ? $html->getAttribute('data-olg-screen') : null;
            $boards = count($page->findAll('css', '#olg-hangman .hm-board'));
            $setup = $page->find('css', '#olg-hangman .hm-setup') !== null;
            $detail = $message ? $message->getText() : 'No message was rendered.';
            $visible = $root ? mb_substr($root->getText(), 0, 1000) : '(no Hangman root)';
            throw new \Behat\Mink\Exception\ExpectationException(
                'Hangman did not open a playable word: ' . $detail .
                '; screen=' . ($screen ?? '(missing)') . '; boards=' . $boards .
                '; setup=' . ($setup ? 'yes' : 'no') . '; visible text=' . $visible,
                $this->getSession()->getDriver()
            );
        }
    }

    /**
     * Click the actual visible letter button, independent of keyboard layout.
     *
     * @When /^I click the Hangman letter "([A-Z])"$/
     * @param string $letter Expected fixture letter.
     */
    public function click_hangman_letter(string $letter): void {
        $condition = "Array.from(document.querySelectorAll('#olg-hangman button.hm-key')).some(" .
            "node => node.textContent.trim() === " . json_encode($letter) . " && !node.disabled)";
        $this->getSession()->wait(30000, $condition);
        $button = $this->find_hangman_letter($letter);
        if ($button->getAttribute('disabled') !== null) {
            $this->fail_hangman_letter($letter, 'Letter already disabled before clicking.');
        }
        $button->click();
    }

    /**
     * Verify the same clicked letter became disabled and marked correct.
     *
     * @Then /^the Hangman letter "([A-Z])" should be marked correct and disabled$/
     * @param string $letter Expected fixture letter.
     */
    public function hangman_letter_should_be_correct(string $letter): void {
        $condition = "Array.from(document.querySelectorAll('#olg-hangman button.hm-key')).some(" .
            "node => node.textContent.trim() === " . json_encode($letter) .
            " && node.disabled && node.classList.contains('hm-correct'))";
        $this->getSession()->wait(30000, $condition);
        $button = $this->find_hangman_letter($letter);
        $classes = preg_split('/\s+/', trim((string)$button->getAttribute('class')));
        if ($button->getAttribute('disabled') === null || !in_array('hm-correct', $classes, true)) {
            $this->fail_hangman_letter($letter, 'The letter was not marked correct and disabled.');
        }
    }

    /**
     * Find a unique visible letter using its text, not its position.
     *
     * @param string $letter Expected fixture letter.
     * @return \Behat\Mink\Element\NodeElement
     */
    private function find_hangman_letter(string $letter): \Behat\Mink\Element\NodeElement {
        $page = $this->getSession()->getPage();
        $matches = [];
        foreach ($page->findAll('css', '#olg-hangman button.hm-key') as $button) {
            if ($button->isVisible() && trim($button->getText()) === $letter) {
                $matches[] = $button;
            }
        }
        if (count($matches) !== 1) {
            $this->fail_hangman_letter($letter, 'Expected one visible matching button; found ' . count($matches) . '.');
        }
        return $matches[0];
    }

    /**
     * Report the actual game state when a letter cannot be selected or verified.
     *
     * @param string $letter Expected fixture letter.
     * @param string $detail Failure reason.
     */
    private function fail_hangman_letter(string $letter, string $detail): void {
        $page = $this->getSession()->getPage();
        $root = $page->find('css', '#olg-hangman');
        $keys = $page->findAll('css', '#olg-hangman button.hm-key');
        $labels = [];
        foreach ($keys as $key) {
            $labels[] = $key->getText() . '[' . $key->getAttribute('class') . ']';
        }
        $word = $page->find('css', '#olg-hangman .hm-word');
        $result = $page->find('css', '#olg-hangman .hm-result');
        $html = $page->find('css', 'html');
        $screen = $html ? $html->getAttribute('data-olg-screen') : null;
        throw new \Behat\Mink\Exception\ExpectationException(
            'Hangman letter ' . $letter . ': ' . $detail .
            '; screen=' . ($screen ?? '(missing)') .
            '; keyboards=' . count($page->findAll('css', '#olg-hangman .hm-keys')) .
            '; keys=' . count($keys) . '; labels=' . implode(', ', $labels) .
            '; word=' . ($word ? $word->getText() : '(missing)') .
            '; result=' . ($result ? $result->getText() : '(none)') .
            '; visible text=' . ($root ? mb_substr($root->getText(), 0, 1000) : '(no Hangman root)'),
            $this->getSession()->getDriver()
        );
    }
}
