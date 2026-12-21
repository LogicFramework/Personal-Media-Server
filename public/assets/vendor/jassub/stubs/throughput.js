// Stands in for the npm package throughput (MIT, CommonJS, so it cannot be
// imported by a browser). It only feeds JASSUB's debug statistics, which the
// player never turns on: every measurement reads 0.
export default function throughput() {
    return () => 0;
}
