import assert from 'node:assert/strict';
import test from 'node:test';
import {quizWording} from '../study/quiz_wording.js';

test('removes source locations while preserving meaningful quiz numbers', () => {
    const cases = [
        ['طبق صفحات ۷۸ و ۸۱، چه رابطه‌ای وجود دارد؟', 'چه رابطه‌ای وجود دارد؟'],
        ['• طبق صفحات ۶۴ تا ۶۶، چرا CNN؟', 'چرا CNN؟'],
        ['با استناد به صفحه ۵۰ توضیح دهید.', 'توضیح دهید.'],
        ['طبق صفحات ۸۱، ۸۸، ۸۹ و ۹۳، اجزا را جفت کنید.', 'اجزا را جفت کنید.'],
        ['• بر اساس معماری در صفحات ۹۰ تا ۹۲، مرتب کنید.', 'بر اساس معماری، مرتب کنید.'],
        ['According to slides 5–7, what is 2 × 4?', 'what is 2 × 4?'],
        ['Calculate the mean (page 39).', 'Calculate the mean.'],
        ['طبق صفحه ۷۷، -3 + 5 = ؟', '-3 + 5 = ؟'],
    ];
    for (const [input, expected] of cases) assert.equal(quizWording(input), expected);
    for (const value of ['۸×۸×۶۴', 'Choose 2 of 5', 'Page size is 4096 bytes.', 'صفحه کلید چیست؟']) {
        assert.equal(quizWording(value), value);
    }
});
