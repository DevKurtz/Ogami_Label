import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveLandingPage } from '../resources/js/landingPage.js';
import { handleMessageEnter } from '../resources/js/messageInput.js';

test('paid companies land on upload and others see subscription', () => {
    assert.equal(resolveLandingPage({ active_paid: true }), 'upload');
    assert.equal(resolveLandingPage({ active_paid: false }), 'subscription');
    assert.equal(resolveLandingPage(null), 'subscription');
    assert.equal(resolveLandingPage({ active_paid: true }, 'subscription'), 'subscription');
});

function keyEvent(overrides = {}) {
    let prevented = false;
    return {
        ...overrides,
        preventDefault() { prevented = true; },
        wasPrevented() { return prevented; },
    };
}

test('Enter sends once and Shift+Enter preserves the newline', () => {
    let sent = 0;
    const enter = keyEvent();
    handleMessageEnter(enter, () => sent++);
    assert.equal(enter.wasPrevented(), true);
    assert.equal(sent, 1);

    const shiftEnter = keyEvent({ shiftKey: true });
    handleMessageEnter(shiftEnter, () => sent++);
    assert.equal(shiftEnter.wasPrevented(), false);
    assert.equal(sent, 1);
});

test('composing text and repeated Enter do not send messages', () => {
    let sent = 0;
    for (const event of [keyEvent({ isComposing: true }), keyEvent({ keyCode: 229 }), keyEvent({ repeat: true })]) {
        handleMessageEnter(event, () => sent++);
    }
    assert.equal(sent, 0);
});
