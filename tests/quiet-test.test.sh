#!/usr/bin/env bash
set -eu
cd "$(dirname "$0")"
for invalid in 16 bad; do
    rc=0
    CI='' TEST_CPU_PERCENT="$invalid" bash quiet-test.sh "$$" || rc=$?
    [[ $rc == 2 ]]
done
CI=true TEST_CPU_PERCENT=bad bash quiet-test.sh "$$"
if [[ -f "$HOME/.config/systemd/user/quiettests.slice" ]]; then
    CI='' bash quiet-test.sh "$$"
    group=$(cut -d: -f3 /proc/$$/cgroup)
    [[ $group == */quiettests.slice/quiet-tests-*.scope ]]
    read -r quota period < "/sys/fs/cgroup$group/cpu.max"
    (( quota * 100 <= period * 15 ))
fi
