import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';

type MonthNavProps = {
    prevHref: NonNullable<InertiaLinkProps['href']>;
    nextHref: NonNullable<InertiaLinkProps['href']>;
};

export function MonthNav({ prevHref, nextHref }: MonthNavProps) {
    return (
        <div className="flex items-center gap-2">
            <Button variant="outline" size="icon" asChild aria-label="前の月">
                <Link href={prevHref} preserveScroll>
                    <ChevronLeft className="size-4" />
                </Link>
            </Button>
            <Button variant="outline" size="icon" asChild aria-label="次の月">
                <Link href={nextHref} preserveScroll>
                    <ChevronRight className="size-4" />
                </Link>
            </Button>
        </div>
    );
}
