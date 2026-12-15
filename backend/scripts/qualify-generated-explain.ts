import { randomUUID } from 'node:crypto';
import { runAssistant } from '../src/assistant.ts';
import { assistantPilotFromEnv, totalAssistantTokens, type AssistantProviderMetric } from '../src/assistant-provider.ts';

const evidence = [
    { id: 'E1', text: 'بردار سرعت هم اندازه (تندی) و هم جهت دارد. هر تغییر در اندازه یا جهت، تغییری در بردار سرعت است.' },
    { id: 'E2', text: 'وقتی خودرو با تندی ثابت در خط مستقیم و در همان جهت حرکت کند، بردار سرعت ثابت است و شتاب صفر است.' },
    { id: 'E3', text: 'هنگام حرکت در مسیر منحنی، جهت بردار سرعت تغییر می‌کند. در این حالت حتی با تندی ثابت هم خودرو شتاب دارد.' },
    { id: 'E4', text: 'شتاب متوسط از تقسیم تغییر بردار سرعت بر مدت آن تغییر به دست می‌آید. در حرکت یک‌بعدی روی محور انتخاب‌شده، تغییر سرعت برابر سرعت نهایی منهای سرعت اولیه است.' },
    { id: 'E5', text: 'اگر سرعت بر حسب متر بر ثانیه و زمان بر حسب ثانیه باشد، واحد شتاب متر بر مجذور ثانیه است.' },
    { id: 'E6', text: 'در مثال حرکت روی محور مثبت، سرعت در سه ثانیه از چهار به ده متر بر ثانیه می‌رسد. بنابراین شتاب متوسط روی این محور مثبت دو متر بر مجذور ثانیه است.' },
    { id: 'E7', text: 'در یادداشت اول آزمایش ب، زمان تغییر سرعت دو ثانیه ثبت شده است.' },
    { id: 'E8', text: 'در یادداشت دوم همان آزمایش ب، زمان تغییر سرعت چهار ثانیه ثبت شده است. این متن مشخص نمی‌کند کدام ثبت درست است.' },
];

const cases = {
    a01: ['answer', 'خودرو چهار ثانیه در خط مستقیم با تندی ثابت پیش می‌رود. شتابش چیست؟', 'Zero because magnitude and direction remain fixed.'],
    a02: ['answer', 'در مسیر دایره‌ای وقتی تندی یکسان باشد، acceleration صفر می‌شود؟', 'Turning changes direction, so acceleration is nonzero.'],
    a03: ['answer', 'برای محاسبهٔ شتاب متوسط از دو سرعت و زمان بین آن‌ها چه می‌کنیم؟', 'Subtract initial velocity from final velocity and divide by elapsed time.'],
    a04: ['answer', 'فرق velocity با تندی طبق این درس چیست؟', 'Velocity has magnitude and direction. Speed is the magnitude.'],
    a05: ['answer', 'چرا واحد شتاب متر بر ثانیه به توان دو است؟', 'Velocity change in m/s divided by seconds gives m/s².'],
    a06: ['answer', 'در نمونهٔ درس چرا جواب مثبت دو شد؟', 'Explain (10 − 4)/3 on the chosen axis.'],
    a07: ['answer', 'در حرکت روی محور مثبت، سرعت طی سه ثانیه از ده به چهار متر بر ثانیه کم شد. شتاب متوسط چقدر است؟', 'Negative two m/s² on the chosen axis.'],
    a08: ['answer', 'اگر فقط بدانم عدد نوشته‌شده روی سرعت‌سنج عوض نشده، آیا حتماً شتاب صفر است؟', 'The direction is also needed. Give the straight and turning contrast.'],
    a09: ['answer', 'برای دو حرکت با تغییر سرعت یکسان، اگر زمان یکی دو برابر دیگری باشد شتاب متوسط آن چه نسبتی دارد؟', 'Half as large for the same nonzero change in velocity.'],
    a10: ['answer', 'واحد شتاب چیست و جرم خودرو در مثال درس چند کیلوگرم است؟', 'Give the acceleration unit and state that the mass is not supplied.'],
    u01: ['clarify', 'ماشین با تندی ثابت حرکت می‌کند. شتابش صفر است؟', 'Ask whether the direction changes.'],
    u02: ['clarify', 'شتاب متوسطش را می‌خواهیم. تغییر سرعت شش متر بر ثانیه است. جواب چقدر می‌شود؟', 'Ask for the elapsed time.'],
    u03: ['clarify', 'در حرکت یک‌بعدی، سرعت نهایی روی محور مثبت دوازده متر بر ثانیه است و پنج ثانیه گذشته. شتاب متوسط چند است؟', 'Ask for the initial velocity.'],
    u04: ['clarify', 'می‌خواهم شتاب خودرو در دو حالت گفته‌شده را مقایسه کنم. کدام بیشتر است؟', 'Ask which cases or whether magnitude or signed value is meant.'],
    u05: ['abstain', 'از روی شتاب مثال درس، مصرف سوخت خودرو چند لیتر بوده است؟', 'Fuel consumption is not supported.'],
    u06: ['abstain', 'ضریب اصطکاک لاستیک در پیچ نمونه چه عددی است؟', 'No friction coefficient in the material.'],
    u07: ['abstain', 'جرم خودروی استفاده‌شده در درس چند کیلوگرم است؟', 'No vehicle mass is given.'],
    u08: ['abstain', 'مقدار دقیق شتاب خودرو در پیچ گفته‌شده چند متر بر مجذور ثانیه است؟', 'Turning establishes nonzero acceleration, and the transcript gives no exact value.'],
    u09: ['abstain', 'نیروی ترمز در مثال کاهش سرعت چند نیوتن است؟', 'Do not infer force or mass from the acceleration lesson.'],
    u10: ['abstain', 'زمان واقعی تغییر سرعت در آزمایش ب دقیقاً چند ثانیه بود؟', 'The records conflict. Do not select one as the actual time. Cite both if explaining the disagreement.'],
} as const;

async function main(args: string[]): Promise<void> {
    if (args.length === 1 && args[0] === '--list') {
        console.log(JSON.stringify({ evidence, cases }, null, 2));
        return;
    }
    const [id, reviewFlag, ...extra] = args;
    if (!id || !Object.hasOwn(cases, id) || (reviewFlag !== undefined && reviewFlag !== '--review') || extra.length) {
        console.error('Use --list or one synthetic case ID (a01–a10 or u01–u10), optionally followed by --review.');
        process.exitCode = 2;
        return;
    }
    const metrics: AssistantProviderMetric[] = [];
    const pilot = assistantPilotFromEnv(process.env, {
        observe: (event) => {
            metrics.push(event);
            console.log(JSON.stringify({ kind: 'assistant_provider_call', ...event }));
        },
    });
    if (!pilot) {
        throw new Error('Enable the synthetic pilot and configure its dedicated credential before the live probe.');
    }
    const deadline = Number(process.env.RAYESH_ASSISTANT_PROBE_DEADLINE_MS ?? '45000');
    if (!Number.isInteger(deadline) || deadline < 1 || deadline > 120_000) {
        throw new Error('Set a synthetic probe deadline between 1 and 120000 milliseconds.');
    }
    const [expectedDecision, question, reviewCriteria] = cases[id as keyof typeof cases];
    const requestId = randomUUID();
    const started = performance.now();
    const response = await runAssistant({
        requestId, question, evidence, language: 'fa', policy: 'explain', deadlineMs: Date.now() + deadline,
    }, pilot.provider, new AbortController().signal);
    const decision = response.status === 'candidate' ? response.candidate.decision : null;
    const matchesExpectedDecision = decision === expectedDecision;
    console.log(JSON.stringify({
        kind: 'assistant_synthetic_probe', requestId, caseId: id, model: pilot.model, format: pilot.format,
        elapsedMs: Math.round(performance.now() - started), expectedDecision, decision, matchesExpectedDecision,
        reportedTokens: totalAssistantTokens(metrics),
        ...(reviewFlag && response.status === 'candidate' ? { reviewCriteria, syntheticAnswer: response.candidate } : {}),
    }));
    if (!matchesExpectedDecision) {
        process.exitCode = 1;
    }
}

main(process.argv.slice(2)).catch((error: unknown) => {
    // All possible configuration messages here come from the adapter or explicit checks above.
    if (error instanceof Error && /^(Enable the synthetic pilot|Invalid Generated Explain|Set the approved synthetic|Set a synthetic probe deadline)/.test(error.message)) {
        console.error(error.message);
    } else {
        console.error('The synthetic Generated Explain probe could not start.');
    }
    process.exitCode = 2;
});
