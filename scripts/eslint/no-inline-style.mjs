/**
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const styleAttribute = /<[a-z][\w:.-]*(?:\s+[^\s"'<>/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>`]+))?)*\s+style\s*=/gi;
const message = "Put styling in a stylesheet or Bootstrap utility classes, not a style attribute.";

export default {
    meta: {
        type: "problem",
        schema: [],
        messages: { inlineStyle: message },
    },
    create(context) {
        function text(node) {
            if (node.type === "Literal" && typeof node.value === "string") {
                return node.value;
            }
            if (node.type === "BinaryExpression" && node.operator === "+") {
                return text(node.left) + text(node.right);
            }
            return "__EXPRESSION__";
        }

        function check(node, values) {
            const count = Math.max(0, ...values
                .filter(value => typeof value === "string")
                .map(value => [...value.matchAll(styleAttribute)].length));
            for (let i = 0; i < count; i++) {
                context.report({ node, messageId: "inlineStyle" });
            }
        }

        return {
            Literal(node) {
                if (node.parent.type !== "BinaryExpression" || node.parent.operator !== "+") {
                    check(node, [node.value]);
                }
            },
            BinaryExpression(node) {
                if (node.operator === "+" &&
                    (node.parent.type !== "BinaryExpression" || node.parent.operator !== "+")) {
                    check(node, [text(node)]);
                }
            },
            TemplateLiteral(node) {
                const tagged = node.parent.type === "TaggedTemplateExpression";
                const part = quasi => tagged ? quasi.value.raw : quasi.value.cooked;
                let values = [part(node.quasis[0])];
                node.expressions.forEach((expression, index) => {
                    const choices = expression.type === "ConditionalExpression"
                        ? [text(expression.consequent), text(expression.alternate)]
                        : [text(expression)];
                    values = values.flatMap(value => choices.map(choice => value + choice + part(node.quasis[index + 1])))
                        .slice(0, 64);
                });
                check(node, values);
            },
            CallExpression(node) {
                if (node.callee.type === "MemberExpression" &&
                    !node.callee.computed && node.callee.property.name === "attr" &&
                    node.arguments.length >= 2 && node.arguments[0].value === "style") {
                    context.report({ node, messageId: "inlineStyle" });
                }
            },
        };
    },
};
