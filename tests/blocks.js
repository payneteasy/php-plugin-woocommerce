'use strict'
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const path = require('node:path')
const source = name => fs.readFileSync(path.join(__dirname, '../payneteasy-payment-gateway/assets/js', name), 'utf8')

async function check(form, cpf) {
    let payment, setup, index = 0
    const state = []
    const settings = {
        available: true, IS_FORM: form, IS_SSN_REQUIRED: cpf, currentMonth: '202612',
        testCard: { ccn: '4444 5555 6666 1111', name: 'Test Name', year: 2028, month: 1 }
    }
    const context = vm.createContext({
        document: { querySelector: () => null },
        wp: { i18n: { __: s => s }, element: {
            createElement: (type, props, ...children) => ({ type, props, children }),
            useEffect: fn => fn(),
            useState: initial => {
                const slot = index++
                if (!(slot in state)) state[slot] = initial
                return [state[slot], next => {
                    state[slot] = typeof next === 'function' ? next(state[slot]) : next
                }]
            }
        } },
        wc: { wcBlocksRegistry: { registerPaymentMethod: m => { payment = m } },
            wcSettings: { getSetting: () => ({ wc_payneteasy: settings }) } }
    })
    context.window = context
    vm.runInContext(source('checkout.js'), context)
    vm.runInContext(source('blocks.js'), context)
    assert.equal(payment.name, 'wc_payneteasy')
    assert.equal(payment.canMakePayment(), true)
    const validate = values => Array.from(context.PayneteasyCheckout.invalid(values))
    for (const number of ['', '0'.repeat(13), '0'.repeat(16), '0'.repeat(19)])
        assert.deepEqual(validate({ credit_card_number: number }), ['credit_card_number'])
    assert.deepEqual(validate({ expire_month: '11', expire_year: '2026' }), ['expire_month', 'expire_year'])
    assert.deepEqual(validate({ expire_month: '12', expire_year: '2026' }), [])

    const render = () => payment.content.type({
        eventRegistration: { onPaymentSetup: fn => { setup = fn } },
        emitResponse: { responseTypes: { SUCCESS: 'ok', ERROR: 'error' } }
    })
    const tree = render()
    assert.equal((await setup()).type, form && !cpf ? 'ok' : 'error')
    function fill(node) {
        if (!node || !node.children) return
        const id = node.props?.id
        if (id === 'payneteasy-cvv2' || id === 'payneteasy-ssn')
            node.props.onChange({ target: { value: id === 'payneteasy-cvv2' ? '123' : '12345678901' } })
        node.children.forEach(fill)
    }
    fill(tree)
    index = 0
    render()
    const result = await setup()
    assert.equal(result.type, 'ok')
    const expected = form ? [] : ['credit_card_number', 'card_printed_name', 'expire_month', 'expire_year', 'cvv2']
    if (cpf) expected.push('ssn')
    assert.deepEqual(Object.keys(result.meta.paymentMethodData), expected)
    console.log('PASS Blocks', { form, cpf })
}

Promise.all([check(false, false), check(false, true), check(true, false), check(true, true)])
    .catch(error => { console.error(error); process.exitCode = 1 })
