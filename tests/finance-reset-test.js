const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
    path.join(__dirname, '../js/finance.js'), 'utf8'
);

async function setup(accept = true) {
    const elements = new Map();
    const saves = [];
    let prompts = 0;

    function element() {
        return {
            value: '',
            textContent: '',
            style: {},
            dataset: {},
            handlers: {},
            classList: { toggle() {} },
            addEventListener(name, fn) {
                this.handlers[name] = fn;
            },
            replaceChildren() {},
            appendChild() {},
            append() {},
            setAttribute() {},
            reset() {}
        };
    }

    function get(id) {
        if (!elements.has(id)) {
            elements.set(id, element());
        }
        return elements.get(id);
    }

    const context = vm.createContext({
        document: {
            getElementById: get,
            createElement: element,
            querySelector: get
        },
        window: {},
        console,
        confirm: () => {
            prompts++;
            return accept;
        },
        alert: message => assert.fail(message),
        MyPlannerAPI: {
            requireSession: async () => {},
            getState: async () => ({
                finance: {
                    startingBalanceCents: 10000,
                    budgets: {
                        'week:2026-01-05': 5000
                    },
                    transactions: [
                        {
                            id: '1',
                            type: 'expense',
                            amountCents: 2744,
                            date: '2026-01-05',
                            category: 'Food',
                            title: 'Lunch'
                        },
                        {
                            id: '2',
                            type: 'income',
                            amountCents: 2000,
                            date: '2026-01-05',
                            category: 'Paycheck',
                            title: 'Pay'
                        }
                    ]
                }
            }),
            bills: async () => ({ bills: [] }),
            saveSection: async (section, data) => {
                assert.equal(section, 'finance');
                saves.push(JSON.parse(JSON.stringify(data)));
            }
        }
    });

    vm.runInContext(source, context);
    await new Promise(resolve => setImmediate(resolve));

    function submit(id) {
        get(id).handlers.submit({
            preventDefault() {},
            target: get(id)
        });
    }

    return {
        get,
        submit,
        saves,
        balance: () => get('financeBalance').textContent,
        prompts: () => prompts,

        setBalance(value) {
            get('startingBalance').value = value;
            submit('startingBalanceForm');
        },

        addTransaction(type, amount) {
            get('transactionType').value = type;
            get('transactionAmount').value = amount;
            get('transactionDescription').value = 'Test transaction';
            get('transactionCategory').value =
                type === 'income' ? 'Paycheck' : 'Food';
            submit('transactionForm');
        }
    };
}

// Test 1: Confirming the reset clears the balance
// and previous transactions.
test('confirmed reset clears transactions and saves zero balance', async () => {
    const app = await setup();

    assert.equal(app.balance(), '$92.56');

    app.setBalance('0');

    assert.equal(app.prompts(), 1);
    assert.equal(app.balance(), '$0.00');
    assert.equal(app.saves.length, 1);
    assert.equal(app.saves[0].startingBalanceCents, 0);
    assert.deepEqual(app.saves[0].transactions, []);
    assert.deepEqual(app.saves[0].budgets, {
        'week:2026-01-05': 5000
    });
});

// Test 2: Canceling the reset preserves existing data.
test('canceling reset preserves balance and avoids saving', async () => {
    const app = await setup(false);

    app.setBalance('0');

    assert.equal(app.prompts(), 1);
    assert.equal(app.balance(), '$92.56');
    assert.equal(app.saves.length, 0);
});

// Test 3: Updating to a nonzero starting balance
// preserves previous transactions.
test('nonzero starting balance preserves transactions', async () => {
    const app = await setup();

    app.setBalance('200');

    assert.equal(app.prompts(), 0);
    assert.equal(app.balance(), '$192.56');
    assert.equal(app.saves[0].transactions.length, 2);
});

// Test 4: New income and expenses work after a reset.
test('new income and expenses work after reset', async () => {
    const app = await setup();

    app.setBalance('0.00');

    app.addTransaction('income', '50');
    assert.equal(app.balance(), '$50.00');

    app.addTransaction('expense', '10');
    assert.equal(app.balance(), '$40.00');

    assert.equal(app.saves.at(-1).transactions.length, 2);
});
