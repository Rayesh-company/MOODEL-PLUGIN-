import type { Json } from './jobs.ts';

const questionTypes = ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering'] as const;
type QuestionType = typeof questionTypes[number];

type Source = { sourceRevisionId: number; fingerprint: string; text: string };
type SourceLine = { start: number; end: number; text: string };

type Question = {
    questiontext: string;
    generalfeedback: string;
    quote: string;
} & (
    { qtype: 'multichoice'; answers: Array<{ text: string; iscorrect: boolean; feedback: string }> }
    | { qtype: 'truefalse'; correctanswer: boolean; feedbacktrue: string; feedbackfalse: string }
    | { qtype: 'shortanswer'; acceptedanswers: string[] }
    | { qtype: 'essay'; rubric: string }
    | { qtype: 'match'; pairs: Array<{ question: string; answer: string }> }
    | { qtype: 'ordering'; items: string[] }
);

type FailureCode = 'invalid_source' | 'invalid_configuration' | 'unsupported_type' | 'insufficient_evidence' | 'result_too_large';
type DraftFailure = { kind: 'quiz_draft_error'; code: FailureCode };

const phrases = {
    en: {
        name: 'Question',
        multiple: 'Which term completes the statement according to the source?',
        brief: 'Complete the statement using the term in the source.',
        boolean: 'Does the following statement match the source?',
        essay: 'Explain the statement in your own words. Support your answer using the source.',
        match: 'Match each term with its definition from the source.',
        order: 'Arrange the steps in the order given in the source.',
        feedback: 'Check the referenced passage in the source.',
        correct: 'This term appears in the referenced statement.',
        rubric: 'Explain the idea accurately, support it with the cited passage, and use your own words.',
    },
    fa: {
        name: 'پرسش',
        multiple: 'با توجه به منبع، کدام واژه جای خالی را کامل می‌کند؟',
        brief: 'جمله را با واژه‌ای از منبع کامل کنید.',
        boolean: 'آیا عبارت زیر با منبع مطابقت دارد؟',
        essay: 'عبارت را به زبان خود توضیح دهید و پاسخ را با استناد به منبع پشتیبانی کنید.',
        match: 'هر اصطلاح را با تعریف آن در منبع جفت کنید.',
        order: 'مراحل را به همان ترتیبی بچینید که در منبع آمده‌اند.',
        feedback: 'بخش ارجاع‌شده را در منبع بررسی کنید.',
        correct: 'این واژه در عبارت ارجاع‌شده آمده است.',
        rubric: 'مفهوم را دقیق و به زبان خود توضیح دهید و از بخش ارجاع‌شده شاهد بیاورید.',
    },
};

export function quizFailure(code: FailureCode): DraftFailure {
    return { kind: 'quiz_draft_error', code };
}

function isQuestionType(value: Json): value is QuestionType {
    return questionTypes.some((type) => type === value);
}

function words(text: string) {
    return [...text.matchAll(/[\p{L}\p{M}][\p{L}\p{M}\p{N}\u200C]+/gu)]
        .filter(([term]) => term.length <= 40);
}

function sourceLines(text: string): { lines: SourceLine[]; omittedBytes: number } {
    let omittedBytes = 0;
    const lines = [...text.matchAll(/[^\r\n]+/g)].flatMap((line) => {
        const content = line[0].trim();
        if (content.length > 700) {
            omittedBytes += Buffer.byteLength(line[0], 'utf8');
            return [];
        }
        if (content.length < 3) {
            return [];
        }
        const start = line.index + line[0].indexOf(content);
        return [{ text: content, start, end: start + content.length }];
    });
    return { lines, omittedBytes };
}

/** Group only adjacent source lines, preserving their exact evidence range. */
function groups<T>(text: string, lines: SourceLine[], parse: (line: string) => T | null) {
    const result: Array<{ values: T[]; quote: string }> = [];
    let members: T[] = [];
    let start = 0;
    let end = 0;
    const flush = () => {
        if (members.length >= 3) {
            result.push({ values: members, quote: text.slice(start, end) });
        }
        members = [];
    };

    for (const line of lines) {
        const member = parse(line.text);
        if (member === null || (members.length && !/^[\t ]*\r?\n[\t ]*$/.test(text.slice(end, line.start)))) {
            flush();
        }
        if (member !== null) {
            if (members.length === 0) {
                start = line.start;
            }
            members.push(member);
            end = line.end;
        }
    }
    flush();
    return result;
}

function definition(line: string) {
    const parts = line.match(/^([^:：]{1,70})[:：]\s+(.+)$/u);
    return parts ? { question: parts[1].trim(), answer: parts[2].trim() } : null;
}

function step(line: string) {
    const parts = line.match(/^([0-9۰-۹٠-٩]{1,3})[.)-]\s+(.+)$/u);
    if (!parts) {
        return null;
    }
    const number = Number(parts[1].replace(/[۰-۹٠-٩]/gu, (digit) => String(digit.charCodeAt(0) & 0x0f)));
    return { number, text: parts[2] };
}

function choiceTerms(lines: SourceLine[]) {
    const terms = new Map<string, string>();
    for (const line of lines) {
        for (const [term] of words(line.text)) {
            terms.set(term.toLowerCase(), term);
            if (terms.size === 4) {
                return [...terms.values()];
            }
        }
    }
    return [...terms.values()];
}

function addCandidates(text: string, lines: SourceLine[], label: typeof phrases.en, objective: string,
    types: QuestionType[]): Map<QuestionType, Question[]> {
    const output = new Map<QuestionType, Question[]>(types.map((type) => [type, []]));
    const terms = output.has('multichoice') ? choiceTerms(lines) : [];
    const objectiveTerms = new Set(words(objective).map(([term]) => term.toLowerCase()));
    const ordered = lines.map((line) => ({
        line,
        score: words(line.text).filter(([term]) => objectiveTerms.has(term.toLowerCase())).length,
    })).sort((left, right) => right.score - left.score);

    for (const { line: { text: quote } } of ordered) {
        const generalfeedback = label.feedback;
        output.get('truefalse')?.push({
            qtype: 'truefalse', questiontext: label.boolean + '\n' + quote, quote, generalfeedback,
            correctanswer: true, feedbacktrue: label.correct, feedbackfalse: label.feedback,
        });
        output.get('essay')?.push({
            qtype: 'essay', questiontext: label.essay + '\n' + quote, quote, generalfeedback, rubric: label.rubric,
        });

        const [word] = words(quote);
        if (!word) {
            continue;
        }
        const term = word[0];
        const masked = quote.slice(0, word.index) + '_____' + quote.slice(word.index + term.length);
        output.get('shortanswer')?.push({
            qtype: 'shortanswer', questiontext: label.brief + '\n' + masked, quote, generalfeedback, acceptedanswers: [term],
        });
        const options = terms.filter((candidate) => candidate.toLowerCase() !== term.toLowerCase()).slice(0, 3);
        if (options.length >= 1) {
            output.get('multichoice')?.push({
                qtype: 'multichoice', questiontext: label.multiple + '\n' + masked, quote, generalfeedback,
                answers: [
                    ...options.map((text) => ({ text, iscorrect: false, feedback: label.feedback })),
                    { text: term, iscorrect: true, feedback: label.correct },
                ],
            });
        }
    }

    const matching = output.get('match');
    if (matching) {
        for (const { values, quote } of groups(text, lines, definition)) {
            if (values.length <= 8 && new Set(values.map((pair) => pair.question)).size === values.length &&
                new Set(values.map((pair) => pair.answer)).size === values.length) {
                matching.push({
                    qtype: 'match', questiontext: label.match, quote, generalfeedback: label.feedback, pairs: values,
                });
            }
        }
    }
    const ordering = output.get('ordering');
    if (ordering) {
        for (const { values, quote } of groups(text, lines, step)) {
            if (values.length <= 8 && values[0].number > 0 &&
                values.every((item, index) => item.number === values[0].number + index) &&
                new Set(values.map((item) => item.text)).size === values.length) {
                ordering.push({
                    qtype: 'ordering', questiontext: label.order, quote, generalfeedback: label.feedback,
                    items: values.map((item) => item.text),
                });
            }
        }
    }
    return output;
}

/** Produce deterministic fixture questions from one authorized revision. */
export function draftQuiz(source: Source, intent: Record<string, Json>) {
    const { language, types, count, objective } = intent;
    const variant = intent.variant === undefined ? 0 : intent.variant;
    if ((language !== 'en' && language !== 'fa') || !Array.isArray(types) || types.length < 1 ||
        typeof count !== 'number' || !Number.isInteger(count) || count < types.length || count > 20 ||
        new Set(types).size !== types.length ||
        typeof variant !== 'number' || !Number.isSafeInteger(variant) || variant < 0 ||
        (objective !== undefined && (typeof objective !== 'string' || Buffer.byteLength(objective) > 12_000 ||
            [...objective].length > 2000))) {
        return quizFailure('invalid_configuration');
    }
    if (!types.every(isQuestionType)) {
        return quizFailure('unsupported_type');
    }

    const label = phrases[language];
    const { lines, omittedBytes } = sourceLines(source.text);
    const pools = addCandidates(source.text, lines, label, objective ?? '', types);
    if (types.some((type) => !pools.get(type)?.length)) {
        return quizFailure('insufficient_evidence');
    }

    const questions = [];
    for (let round = 0; questions.length < count; round++) {
        const previous = questions.length;
        for (const type of types) {
            const pool = pools.get(type);
            const candidate = pool && round < pool.length ? pool[(round + variant % pool.length) % pool.length] : undefined;
            if (candidate) {
                const { quote, ...question } = candidate;
                questions.push({
                    ...question, name: `${label.name} ${questions.length + 1}`, mark: 1, defaultmark: 1,
                    evidence: { sourceRevisionId: source.sourceRevisionId, quote },
                });
                if (questions.length === count) {
                    break;
                }
            }
        }
        if (questions.length === previous) {
            return quizFailure('insufficient_evidence');
        }
    }

    const totalBytes = Buffer.byteLength(source.text, 'utf8');
    return {
        kind: 'quiz_draft' as const, sourceRevisionId: source.sourceRevisionId, fingerprint: source.fingerprint, language,
        coverage: { processedBytes: totalBytes - omittedBytes, totalBytes }, questions,
    };
}
