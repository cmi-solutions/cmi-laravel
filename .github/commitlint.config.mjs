// Tip: GitHub's squash merge appends " (#NN)" to the PR title, so keep PR titles under 94 characters.
export default {
    extends: ['@commitlint/config-conventional'],
    rules: {
        'header-max-length': [2, 'always', 100],
        // Warnings only: squash merges copy every commit body, and its long lines, into one message.
        'body-max-line-length': [1, 'always', 100],
        'footer-max-line-length': [1, 'always', 100],
        'subject-case': [2, 'never', ['sentence-case', 'start-case', 'pascal-case', 'upper-case']],
        'scope-case': [2, 'always', 'lower-case'],
        'type-enum': [2, 'always', ['feat', 'fix', 'docs', 'refactor', 'test', 'chore', 'ci', 'release']],
    },
};
