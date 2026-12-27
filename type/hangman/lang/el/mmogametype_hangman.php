<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Hangman for Octopus Learning Games.
 *
 * @package mmogametype_hangman
 * @copyright 2026 Vasilis Daloukas
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['aduelintro'] = 'Τέσσερις ίδιες λέξεις για τους δύο αντιπάλους. Για κάθε λύση κερδίζεις 6 βαθμούς μείον τα λάθη σου. Αν κάνεις λιγότερα λάθη από τον αντίπαλο, παίρνεις άλλους 2 βαθμούς.';
$string['aloneintro'] = 'Βρες τη λέξη πριν κάνεις 6 λάθη. Κερδίζεις 6 βαθμούς μείον τα λάθη σου. Κάθε παίκτης προχωρά με τον δικό του ρυθμό.';
$string['avatars'] = 'Διάλεξε avatar';
$string['back'] = 'Πίσω';
$string['bankhelp'] = 'Επίλεξε κατηγορία με ερωτήσεις σύντομης απάντησης. Η εκφώνηση είναι το στοιχείο για τη λέξη. Χρησιμοποιείται η πρώτη κατάλληλη απάντηση με βαθμό 100% στα ελληνικά ή στα αγγλικά. Στο ADuel χρειάζονται τουλάχιστον τέσσερις ερωτήσεις.';
$string['busy'] = 'Το παιχνίδι είναι απασχολημένο. Δοκίμασε ξανά.';
$string['choose'] = 'Πόσοι θα παίξετε σε αυτή τη συσκευή;';
$string['control_close'] = 'Κλείσιμο γύρου και αποκάλυψη λέξης';
$string['control_next'] = 'Επόμενος γύρος';
$string['control_pause'] = 'Παύση';
$string['control_start'] = 'Έναρξη παιχνιδιού';
$string['counters'] = 'Το βρήκαν {$a->won} · Δεν το βρήκαν {$a->lost} · Παίζουν ακόμη {$a->live}';
$string['duel'] = 'Μονομαχία';
$string['emptybank'] = 'Δεν βρέθηκε κατάλληλη λέξη. Έλεγξε τις ερωτήσεις σύντομης απάντησης και τις επιλεγμένες κατηγορίες.';
$string['errors'] = 'Λάθη';
$string['expired'] = 'Η συνεδρία έληξε. Άνοιξε ξανά το παιχνίδι.';
$string['feedback'] = 'Αποτέλεσμα';
$string['insufficient'] = 'Το ADuel χρειάζεται τουλάχιστον 4 κατάλληλες ερωτήσεις σύντομης απάντησης.';
$string['keyboard'] = 'Με πεζά παίζει ο αριστερός, με κεφαλαία ο δεξιός. Μπορείτε επίσης να πατήσετε τα γράμματα στην οθόνη.';
$string['left'] = 'Αριστερά · πεζά';
$string['lose'] = 'Ο αντίπαλος κέρδισε τη λέξη';
$string['lost'] = 'Η προσπάθεια τελείωσε';
$string['mastered'] = 'Λέξεις που βρέθηκαν στην τελευταία προσπάθεια';
$string['mode_aduel'] = 'Κρεμάλα · ADuel (ασύγχρονη μονομαχία)';
$string['mode_alone'] = 'Κρεμάλα · Alone / Split (1 ή 2 παίκτες)';
$string['mode_step'] = 'Κρεμάλα · Step (κοινή λέξη)';
$string['more'] = 'Συνέχεια';
$string['next'] = 'Επόμενη λέξη';
$string['nextduel'] = 'Νέα μονομαχία';
$string['nextleft'] = 'Enter';
$string['nextright'] = 'Enter αριθμητικού ή Shift + Enter';
$string['noassets'] = 'Χρειάζονται τουλάχιστον μία παλέτα και ένα avatar ανά θέση στο mmogame.';
$string['one'] = '1 παίκτης';
$string['opponent'] = 'Λάθη αντιπάλου';
$string['palette'] = 'Χρώμα';
$string['paused'] = 'Αναμονή για τον επόμενο γύρο';
$string['pending'] = 'Εκκρεμεί η προσπάθεια του αντιπάλου';
$string['physical'] = 'Τα δύο πληκτρολόγια αντιστοιχίζονται με Space, πρώτα αριστερά και μετά δεξιά.';
$string['player'] = 'Παίκτης';
$string['playlink'] = 'Άνοιγμα παιχνιδιού';
$string['pluginname'] = 'Κρεμάλα';
$string['points'] = 'Βαθμοί';
$string['privacy:metadata:attemptkey'] = 'Μυστικό κλειδί για τη συγκεκριμένη προσπάθεια.';
$string['privacy:metadata:auserid'] = 'Αναγνωριστικό θέσης του παίκτη στο παιχνίδι.';
$string['privacy:metadata:devicehash'] = 'Ψευδωνυμοποιημένο αναγνωριστικό της συσκευής ανά δραστηριότητα για το ADuel.';
$string['privacy:metadata:errors'] = 'Πλήθος λανθασμένων επιλογών γραμμάτων.';
$string['privacy:metadata:letters'] = 'Γράμματα που επέλεξε ο παίκτης.';
$string['privacy:metadata:mmogame_hangman_attempts'] = 'Προσπάθειες και αποτελέσματα της Κρεμάλας.';
$string['privacy:metadata:score'] = 'Βαθμοί και μπόνους ανά λέξη.';
$string['privacy:metadata:timeanswer'] = 'Χρόνος ολοκλήρωσης της προσπάθειας.';
$string['rank'] = 'Κατάταξη';
$string['refresh'] = 'Ανανέωση αποτελεσμάτων';
$string['reload'] = 'Επιστροφή στην αρχή';
$string['retry'] = 'Δοκίμασε ξανά';
$string['right'] = 'Δεξιά · κεφαλαία';
$string['round'] = 'Γύρος';
$string['seat'] = 'Θέση';
$string['selectcategory'] = 'Επίλεξε τουλάχιστον μία κατηγορία ερωτήσεων.';
$string['setup'] = 'Επιλογή παικτών';
$string['share'] = 'Σύνδεσμος για τους παίκτες';
$string['shortcount'] = 'Σύντομη απάντηση {$a}';
$string['single'] = 'Πάτησε ή άγγιξε ένα γράμμα.';
$string['solved'] = 'Το βρήκες!';
$string['start'] = 'Παίζουμε';
$string['stepintro'] = 'Μία συσκευή ανά παίκτη. Όλοι ψάχνουν την ίδια λέξη. Κάθε λύση δίνει 6 βαθμούς μείον τα λάθη. Ο εκπαιδευτικός κλείνει τον γύρο.';
$string['storageerror'] = 'Η συσκευή δεν μπορεί να αποθηκεύσει την ταυτότητα του παίκτη. Ενεργοποίησε την τοπική αποθήκευση.';
$string['tie'] = 'Ισοπαλία';
$string['two'] = '2 παίκτες';
$string['unavailable'] = 'Το παιχνίδι δεν είναι διαθέσιμο. Έλεγξε αν είναι ενεργό και αν ο σύνδεσμος ισχύει.';
$string['wait'] = 'Περιμένουμε τον εκπαιδευτικό να ξεκινήσει το παιχνίδι.';
$string['waitingreveal'] = 'Η λέξη θα φανεί όταν κλείσει ο γύρος.';
$string['win'] = 'Κέρδισες τη λέξη';
$string['wordcount'] = 'Διαθέσιμες ερωτήσεις σύντομης απάντησης {$a}';
