#!/usr/bin/env bash
# Keep a local test run cool: low priority and at most TEST_CPU_PERCENT of one
# CPU for the runner and all its children (1 to 15, default 15).
# The quota needs a systemd user manager; without one the run is only held to a
# single CPU, and says so.
# Does nothing in CI. Usage, before the runner starts any work:
#   bash tests/quiet-test.sh "$$" || exit $?
# Only move the calling process and its future children, never the login shell.
set -eu
[[ ${1:-} == "$PPID" && -z ${CI:-} ]] || exit 0
quota=${TEST_CPU_PERCENT:-15}
[[ $quota =~ ^([1-9]|1[0-5])$ ]] || { echo 'Invalid TEST_CPU_PERCENT' >&2; exit 2; }
# Playwright reloads its config in workers that already share the quota.
if grep -qs '/quiet-tests-[0-9]*\.scope$' "/proc/$PPID/cgroup"; then exit 0; fi
renice -n 10 -p "$PPID" >/dev/null 2>&1 || true
if [[ -z ${XDG_RUNTIME_DIR:-} && -S /run/user/$UID/bus ]]; then
    export XDG_RUNTIME_DIR=/run/user/$UID
fi
slice=()
if [[ -f "$HOME/.config/systemd/user/quiettests.slice" ]]; then
    slice=(Slice s quiettests.slice)
fi
# Attach the existing runner to a transient user scope without restarting it.
if [[ -e /sys/fs/cgroup/cgroup.controllers ]] && command -v busctl >/dev/null &&
    busctl --user call org.freedesktop.systemd1 /org/freedesktop/systemd1 \
        org.freedesktop.systemd1.Manager StartTransientUnit 'ssa(sv)a(sa(sv))' \
        "quiet-tests-$PPID.scope" fail "$((3 + ${#slice[@]} / 3))" "${slice[@]}" PIDs au 1 "$PPID" \
        CPUQuotaPerSecUSec t "$((quota * 10000))" CPUQuotaPeriodUSec t 20000 0 >/dev/null 2>&1; then
    for _ in {1..50}; do
        if grep -qs "/quiet-tests-$PPID.scope$" "/proc/$PPID/cgroup"; then exit 0; fi
        sleep 0.01
    done
fi
# A configured shared budget must also cover simultaneous runs.
if (( ${#slice[@]} )); then
    echo "quiet-test: could not join quiettests.slice" >&2
    exit 1
fi
# Without a user manager there is no quota: use one allowed CPU instead.
if command -v taskset >/dev/null && [[ -r /proc/$PPID/status ]]; then
    cpu=$(awk '/^Cpus_allowed_list:/ {print $2}' "/proc/$PPID/status")
    if taskset -apc "${cpu%%[,-]*}" "$PPID" >/dev/null; then
        echo "quiet-test: no CPU quota without systemd, this run may use one whole CPU" >&2
        exit 0
    fi
fi
echo "quiet-test: no way to limit the CPU here, this run only has a low priority" >&2
