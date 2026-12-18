# @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3

use strict;
use warnings;
use utf8;
use File::Temp qw(tempfile);
use FindBin;
use Test::More;

my ($file, $path) = tempfile(UNLINK => 1);
binmode $file, ':encoding(UTF-8)';
print {$file} "Failed\r\nfailed\nFailed.\nFailed\n\n";
print {$file} "Search by:\n Search by : \n Prescription \n";
print {$file} "mg/dL\nmg dL\nA+\nA-\nYes\nYes\n";
print {$file} "   \r\n\t\n   \n\r\n!?:.\n";
print {$file} "État\nétat!";
close $file or die $!;

open my $report, '-|', $^X, "$FindBin::Bin/reportSimilarConstants.pl", $path or die $!;
binmode $report, ':encoding(UTF-8)';
my $output = join '', <$report>;
ok(close($report), 'reporting possible duplicates is advisory');
like($output, qr/1: "Failed"\n  2: "failed"\n  3: "Failed\."/, 'groups case and punctuation variants in input order');
like($output, qr/6: "Search by:"\n  7: " Search by : "/, 'compares without edge spaces and trailing punctuation');
like($output, qr/8: " Prescription "/, 'reports edge whitespace even without a second spelling');
unlike($output, qr/  4: |Yes|mg|A[+-]/, 'ignores exact repeats and keeps internal punctuation and signs distinct');
like($output, qr/20: "État"\n  21: "état!"/, 'handles UTF-8 and a final line without a newline');

like($output, qr/Leading or trailing whitespace:\n  15: "   "\n/, 'reports a spaces-only constant');
like($output, qr/Leading or trailing whitespace:\n  16: "\\t"\n/, 'reports a tab separately with JSON escaping');
unlike($output, qr/^  (?:5|17|18|19): /m, 'ignores empty separators, repeated padding and punctuation-only lines');

done_testing();
