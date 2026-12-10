#!/usr/bin/env python3
"""Add the date-accuracy fix (GitHub PR #4, commit 3c9c029) on top of the server's local-ai branch.

Run from the repository root (/opt/ttd). It:
  1. takes every change from 3c9c029 that merges cleanly (git cherry-pick --no-commit),
  2. keeps YOUR local-ai version of the 5 files that conflicted, and adds the small
     date-rule edits to them by anchor (each edit is reported),
  3. checks PHP syntax inside the app container,
  4. commits on local-ai only if every edit applied and every file is valid;
     otherwise it puts everything back exactly as it was.
Nothing is restarted and nothing is migrated: the live site does not change.
"""
import re, subprocess, sys

FIX = '3c9c029'
CONFLICTED = ['pulse/app/Services/EditorialPipeline.php', 'pulse/app/Services/FactChecker.php',
              'pulse/app/Services/Rewriter.php', 'pulse/app/Support/PublishGate.php',
              'pulse/resources/editorial/policy.md']
PHP_CHECK = ['app/Services/EditorialPipeline.php', 'app/Services/FactChecker.php', 'app/Services/Rewriter.php',
             'app/Support/PublishGate.php', 'app/Support/DraftCheck.php', 'app/Support/DateContext.php',
             'app/Models/Post.php', 'app/Http/Controllers/FeedController.php', 'app/Http/Controllers/SitemapController.php']

def sh(cmd, cwd=None, check=True):
    r = subprocess.run(cmd, shell=True, cwd=cwd, text=True, capture_output=True)
    if check and r.returncode != 0:
        raise RuntimeError(f'{cmd}\n{r.stdout}{r.stderr}')
    return r

def rollback(why):
    print('\n!! ' + why + '\n!! Putting everything back as it was (no changes kept).')
    sh('git cherry-pick --quit', check=False)
    sh('git reset -q --hard HEAD', check=False)
    sys.exit(1)

report = []
def edit(path, name, fn):
    s = open(path, encoding='utf-8').read()
    if 'DateContext' in s and name != 'policy' and 'date-rule' not in name:
        pass
    out = fn(s)
    if out is None or out == s:
        report.append(f'FAILED  {path}: {name}')
        return False
    open(path, 'w', encoding='utf-8').write(out)
    report.append(f'ok      {path}: {name}')
    return True

def tpl(t):
    # literal replacement: \\1 / \\2 are the captured groups, everything else is copied as-is
    return lambda m: t.replace('\\1', m.group(1)).replace('\\2', m.group(2) if m.re.groups >= 2 else '')

def sub_once(pattern, repl, s, flags=re.M):
    new, n = re.subn(pattern, repl, s, count=1, flags=flags)
    return new if n == 1 else None

# ---- edits for the 5 conflicted files -------------------------------------------------
STALE = r'''\1// Old news is not news: when even the NEWEST dated source is over a week old, hold it
\1// (an Oct. 31 story ran as new on Dec. 7). Setting max_source_age_days, 0 = off.
\1$maxSourceDays = (float) \App\Models\Setting::get('max_source_age_days', 7);
\1if ($maxSourceDays > 0 && ($age = \App\Support\DraftCheck::newestSourceAgeDays($sources)) !== null && $age > $maxSourceDays) {
\1    return $this->holdForResearch($post, $ai, $braveBefore, sprintf('the newest source is %.0f days old (limit %s days): old news must not be published as new', $age, rtrim(rtrim(number_format($maxSourceDays, 1), '0'), '.')));
\1}
\1\2'''

def pipeline_stale(s):
    # Only where holdForResearch() still has the signature this call uses.
    if not re.search(r'function holdForResearch\(Post \$post, AiClient \$ai, int \$braveBefore, string \$reason', s):
        return None
    for anchor in (r'^([ \t]*)(if \(count\(\$sources\) < \$minSources \|\| ! SourcePacket::assess)',
                   r'^([ \t]*)(// ── WRITING)',
                   r'^([ \t]*)(\$brief = \[\'title\' => \$post->title)',
                   r'^([ \t]*)(\$draft = \$this->rewriter->writeArticle\(\$ai, \'new\')'):
        out = sub_once(anchor, tpl(STALE), s)
        if out is not None:
            return out
    return None

def pipeline_loop(s):
    m = re.search(r'^([ \t]*)if \(! \$fixable \|\| \((.*?)\)\) \{', s, re.M)
    if not m:
        return None
    ind, cond = m.group(1), m.group(2)
    new = (f'{ind}// Dates no source states (e.g. "Friday, Nov. 27" when the source says Nov. 25) get one fix pass even on a "ready" draft.\n'
           f'{ind}$dateFlags = empty($dateFlagsChecked) ? \\App\\Support\\DraftCheck::unsupportedDates($draft[\'body\'], $sources) : [];\n'
           f'{ind}$dateFlagsChecked = true;\n'
           f'{ind}if (! $fixable || ({cond} && ! $dateFlags)) {{')
    return s[:m.start()] + new + s[m.end():]

def pipeline_feedback(s):
    block = (r'''\1// Dates no source states: use the date the source gives for that event, or remove it.
\1foreach ($dateFlags ?? [] as $date) {
\1    $feedback .= "- [CHECK DATE] \"{$date}\" does not appear in any source. Find the event it belongs to and use the date the source gives FOR THAT EVENT; "
\1        . "if the source gives only a weekday, count it from that source's publication date with the DATE CONTEXT calendar, or write the weekday alone. Never move a date from another event in the story.\n";
\1}
\1\2''')
    return sub_once(r'^([ \t]*)(\$feedback \.= FactChecker::feedback\(\$fc\);)', tpl(block), s)

FC_PREFIX = (r"""\App\Support\DateContext::block() . "\n\nDATE CHECKS: verify every weekday written next to a date against the "
            . 'CALENDAR above (or, for older dates, the source) and flag a mismatch as critical (fix: the correct weekday, or remove it). '
            . 'Flag as critical "today", "yesterday", "this week" or similar that is not true relative to TODAY, and a headline or lead '
            . 'that presents as new a development whose newest source is more than 7 days before TODAY. Flag as critical a date '
            . 'that belongs to a different event in the sources (e.g. the death date given as the attack date), a source weekday '
            . 'resolved to the wrong calendar date (count it from that source\'s publication date), a wrong year, and any specific '
            . 'date no source states. These checks use the calendar, not your own knowledge; every other fact is still judged '
            . 'against the SOURCE EXCERPTS only.'
            . "\n\n""")

def factchecker(s):
    return sub_once(r'(\$user = )"(HEADLINE: )', lambda m: m.group(1) + FC_PREFIX + m.group(2), s)

def rewriter(s):
    return sub_once(r'(\$user = )(\$task \. )', lambda m: m.group(1) + r'\App\Support\DateContext::block() . "\n\n" . ' + m.group(2), s)

GATE = r'''\1// A weekday that does not match its date is a factual error a calendar settles (policy section 2).
\1if ($bad = \App\Support\DraftCheck::wrongWeekdays((string) $post->body . ' ' . $post->excerpt, $post->published_at)) {
\1    $fails['wrong-weekday'] = 'Weekday does not match the date: ' . implode('; ', array_slice($bad, 0, 3))
\1        . '. Check the date in the sources and use the weekday from the DATE CONTEXT calendar, or write the date without a weekday.';
\1}

\1\2'''

def gate(s):
    i = s.find('public static function originality')
    if i < 0:
        return None
    head, tail = s[:i], s[i:]
    tail2 = sub_once(r'^([ \t]*)(return \$fails;)', tpl(GATE), tail)
    return None if tail2 is None else head + tail2

POLICY_RULES = '''- Never work out a weekday yourself. Write a weekday next to a date only when the DATE CONTEXT calendar
  (or, for older dates, the source) gives that exact pairing; when unsure, write the date alone ("Dec. 2").
  Use "today", "yesterday", "this week" and similar only when true relative to the stated TODAY.
- Keep every date with its own event. Never move a weekday, date or year from one event in a story (an
  attack, a death, a filing, a deadline) to another. A source's bare weekday ("on Friday") is counted from
  that source's publication date; if it cannot be resolved with certainty, write the weekday alone.
- A development whose newest report is more than 7 days old is background, not news: give its date and
  never present it as new in the headline, excerpt or lead.
'''

def policy(s):
    s2 = sub_once(r'^(version: )(\S+)$', lambda m: m.group(1) + m.group(2) + '+dates.2026.12.10', s)
    if s2 is None:
        return None
    anchor = 'Never guess a timezone.\n'
    if anchor in s2:
        return s2.replace(anchor, anchor + POLICY_RULES, 1)
    m = re.search(r'^## 3\.', s2, re.M)
    return None if not m else s2[:m.start()] + POLICY_RULES + '\n' + s2[m.start():]

def main():
    if sh('git rev-parse --abbrev-ref HEAD').stdout.strip() != 'local-ai':
        sys.exit('!! Not on branch local-ai. Nothing changed.')
    if sh('git status --porcelain --untracked-files=no').stdout.strip():
        sys.exit('!! There are uncommitted changes (maybe an unfinished cherry-pick: run "git cherry-pick --abort"). Nothing changed.')
    sh('git fetch -q origin main')
    if sh(f'git cat-file -e {FIX}^{{commit}}', check=False).returncode != 0:
        sys.exit(f'!! Commit {FIX} not found after "git fetch origin main". Nothing changed.')
    sh(f'git cherry-pick --no-commit {FIX}', check=False)       # conflicts expected in the 5 files
    import os
    if not os.path.exists('pulse/app/Support/DateContext.php'):
        rollback('The date fix could not be taken from GitHub (DateContext.php missing).')
    sh('git checkout HEAD -- ' + ' '.join(CONFLICTED))          # keep local-ai's own version of those 5
    sh('git cherry-pick --quit', check=False)

    p = 'pulse/app/Services/'
    ok = all([
        edit(p + 'EditorialPipeline.php', 'fix pass for dates no source states (trigger)', pipeline_loop),
        edit(p + 'EditorialPipeline.php', 'fix pass for dates no source states (instructions)', pipeline_feedback),
        edit(p + 'FactChecker.php', 'calendar + date checks for the fact checker', factchecker),
        edit(p + 'Rewriter.php', 'calendar for the writer', rewriter),
        edit('pulse/app/Support/PublishGate.php', 'wrong-weekday publish rule', gate),
        edit('pulse/resources/editorial/policy.md', 'date rules in the editorial policy', policy),
    ])
    # Optional: the old-news hold. If your local-ai pipeline is shaped differently it is skipped
    # (the AI rules and the fact checker still flag old news as new).
    if not edit(p + 'EditorialPipeline.php', 'hold stories whose newest source is over 7 days old', pipeline_stale):
        report[-1] = report[-1].replace('FAILED ', 'SKIPPED') + ' (optional; your pipeline differs here)'
    print('\n'.join(report))
    if not ok:
        rollback('Some edits could not be placed in your local-ai version (see FAILED lines above). Send this output to Claude.')

    bad = []
    for f in PHP_CHECK:
        r = sh(f'docker compose exec -T app php -l {f}', cwd='pulse', check=False)
        if r.returncode != 0:
            bad.append(f + ': ' + (r.stdout + r.stderr).strip())
    if bad:
        print('\n'.join(bad))
        rollback('PHP syntax check failed (see above). Send this output to Claude.')
    print('ok      PHP syntax check passed for all changed files')

    sh('git add -A pulse/app pulse/resources pulse/database pulse/tests')
    sh('git -c user.name="TheTrueDefender server" -c user.email="server@localhost" commit -q -m "Date accuracy fix (PR #4 / 3c9c029) on top of local-ai"')
    print('\nDONE: committed on local-ai as ' + sh('git log --oneline -1').stdout.strip())
    print('Backup of your previous code: branch local-ai-backup-20261210. Nothing restarted yet.')

if __name__ == '__main__':
    main()
