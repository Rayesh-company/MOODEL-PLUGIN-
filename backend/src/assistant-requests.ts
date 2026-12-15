import { randomUUID } from 'node:crypto';
import { maxAssistantDeadlineMs, runAssistant } from './assistant.ts';
import type { AssistantProvider, AssistantRequest, AssistantResult } from './assistant.ts';

const resultWindowMs = 30_000;
const maxPerInstallation = 8;
const maxTotal = 32;
const unavailable = { status: 'unavailable' } as const;

type Pending = { status: 'pending'; id: string };
type Receipt = Pending | typeof unavailable;
type Poll = Pending | AssistantResult;

interface Entry {
    installation: string;
    owner: string;
    expires: number;
    controller: AbortController;
    timer: NodeJS.Timeout;
    result: AssistantResult | null;
}

/** Bounded, short-lived assistant results in the synthetic processing instance. */
export class AssistantRequests {
    private readonly entries = new Map<string, Entry>();
    private readonly now: () => number;

    constructor(now: () => number = Date.now) {
        this.now = now;
    }

    submit(installation: string, owner: string, request: AssistantRequest, provider: AssistantProvider): Receipt {
        const now = this.now();
        const remaining = request.deadlineMs - now;
        if (remaining <= 0 || remaining > maxAssistantDeadlineMs) {
            return unavailable;
        }
        let count = 0;
        for (const [id, entry] of this.entries) {
            if (entry.expires <= now) {
                this.remove(id, entry);
                continue;
            }
            if (entry.installation === installation) {
                if (entry.owner === owner) {
                    return unavailable;
                }
                count++;
            }
        }
        if (this.entries.size >= maxTotal || count >= maxPerInstallation) {
            return unavailable;
        }

        const id = randomUUID();
        const controller = new AbortController();
        const timer = setTimeout(() => {
            const entry = this.entries.get(id);
            if (entry) {
                this.remove(id, entry);
            }
        }, remaining + resultWindowMs).unref();
        const entry: Entry = { installation, owner, expires: request.deadlineMs + resultWindowMs, controller, timer, result: null };
        this.entries.set(id, entry);
        // Keep only the verified result once the provider finishes. No question or transcript is stored in this entry.
        void runAssistant(request, provider, controller.signal).then((result) => {
            if (this.entries.get(id) === entry) {
                entry.result = result;
            }
        }, () => {
            if (this.entries.get(id) === entry) {
                entry.result = unavailable;
            }
        });
        return { status: 'pending', id };
    }

    poll(installation: string, owner: string, id: string): Poll {
        const entry = this.entries.get(id);
        if (!entry || entry.installation !== installation || entry.owner !== owner) {
            return unavailable;
        }
        if (entry.expires <= this.now()) {
            this.remove(id, entry);
            return unavailable;
        }
        if (!entry.result) {
            return { status: 'pending', id };
        }
        this.remove(id, entry);
        return entry.result;
    }

    private remove(id: string, entry: Entry): void {
        clearTimeout(entry.timer);
        this.entries.delete(id);
        entry.controller.abort();
    }
}
