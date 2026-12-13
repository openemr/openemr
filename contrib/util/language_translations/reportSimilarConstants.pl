#!/usr/bin/perl
# Report potential duplicate translation constants without changing the list.
# @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3

use v5.16;
use warnings;
use JSON::PP;

die "Usage: perl reportSimilarConstants.pl constants.txt\n" unless @ARGV == 1;
open my $input, '<:encoding(UTF-8)', $ARGV[0] or die "Cannot open $ARGV[0]: $!\n";
my %groups;
while (my $constant = <$input>) {
    $constant =~ s/\r?\n\z//;
    my $key = fc $constant;
    $key =~ s/^\s+|[\s.!?:]+$//g;
    if ($key eq '') {
        # Give each whitespace-only spelling its own warning, skipping empty separators.
        next unless $constant =~ /^\s+\z/;
        $key = $constant;
    }

    # Keep the first line of each distinct spelling, including any padding.
    $groups{$key}{$constant} //= $.;
}
close $input or die "Cannot close $ARGV[0]: $!\n";

my $json = JSON::PP->new->allow_nonref->utf8;
for my $key (sort keys %groups) {
    my $lines = $groups{$key};
    my @variants = sort { $lines->{$a} <=> $lines->{$b} } keys %$lines;
    if (@variants > 1) {
        print "Similar constants:\n";
    } elsif ($variants[0] =~ /^\s|\s$/) {
        print "Leading or trailing whitespace:\n";
    } else {
        next;
    }
    for my $variant (@variants) {
        print "  $lines->{$variant}: ", $json->encode($variant), "\n";
    }
}
